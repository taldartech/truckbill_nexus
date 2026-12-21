import {
    AlertTriangle,
    CheckCircle2,
    GitFork,
    Info,
    Plus,
    X,
} from 'lucide-react';
import { useLayoutEffect, useRef } from 'react';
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
import {
    GstPayableByFields,
    type GstPayableByOption,
} from '@/components/bilty/gst-payable-by-fields';
import { computeFreightPreview } from '@/lib/bilty-goods';
import { formatAmount } from '@/lib/display-format';
import {
    mtToKg,
    normalizeEditableDecimal,
    parseNumeric,
    sanitizeDecimalDraft,
} from '@/lib/operational-weight';
import {
    computeMultiPointBalance,
    emptyMultiPointAllocation,
    emptyMultiPointDrop,
    emptyMultiPointPickup,
    renumberMultiPointCodes,
    syncAllocationGoods,
    type MultiPointAllocationDraft,
    type MultiPointDropDraft,
    type MultiPointPickupDraft,
} from '@/lib/ownfleet-trip';
import { cn } from '@/lib/utils';

type NamedOption = { id: string; name: string };

type Props = {
    pickups: MultiPointPickupDraft[];
    drops: MultiPointDropDraft[];
    onChangePickupsAndDrops: (
        pickups: MultiPointPickupDraft[],
        drops: MultiPointDropDraft[],
    ) => void;
    stations: NamedOption[];
    consignors: PartyOption[];
    consignees: PartyOption[];
    goodsTypes: NamedOption[];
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

export function OwnFleetMultiPointSection({
    pickups,
    drops,
    onChangePickupsAndDrops,
    stations,
    consignors,
    consignees,
    goodsTypes,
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
    const sectionRef = useRef<HTMLDivElement>(null);

    const balance = computeMultiPointBalance(
        pickups,
        drops,
        stations,
        consignors,
        consignees,
    );

    const pickupIndexMap = new Map<string, number>();
    pickups.forEach((p, idx) => pickupIndexMap.set(p._key, idx));

    const firstPickupStationId = pickups[0]?.station_id ?? '';
    const firstDropStationId = drops[0]?.station_id ?? '';

    const stationName = (id: string) =>
        stations.find((s) => s.id === id)?.name || 'Select station';

    const goodsTypeOptions: ComboboxOption[] = goodsTypes.map((gt) => ({
        id: gt.id,
        label: gt.name,
    }));

    const renderStationCombobox = (
        id: string,
        name: string,
        label: string,
        value: string,
        onChange: (stationId: string) => void,
        error?: string,
        onAdd?: () => void,
    ) => (
        <SearchableCombobox
            id={id}
            name={name}
            label={label}
            options={stations.map((s) => ({ id: s.id, label: s.name }))}
            value={value}
            onValueChange={onChange}
            required
            clearable={false}
            placeholder="Search and select station..."
            emptyMessage="No stations available."
            error={error}
            addAction={onAdd ? { label: 'Add', onClick: onAdd } : undefined}
        />
    );

    // Default allocation pickup_key to P001 cleanly when empty.
    useLayoutEffect(() => {
        if (pickups.length === 0) {
            return;
        }
        const firstKey = pickups[0]._key;
        let changed = false;
        const nextDrops = drops.map((d) => ({
            ...d,
            allocations: d.allocations.map((a) => {
                if (
                    a.pickup_key === '' ||
                    !pickups.some((p) => p._key === a.pickup_key)
                ) {
                    changed = true;
                    return {
                        ...a,
                        pickup_key: firstKey,
                        goods_type_id:
                            a.goods_type_id || pickups[0].goods_type_id,
                    };
                }
                return a;
            }),
        }));
        if (changed) {
            onChangePickupsAndDrops(pickups, nextDrops);
        }
    }, [drops, onChangePickupsAndDrops, pickups]);

    const addPickup = () => {
        const added = emptyMultiPointPickup(defaultPickupDate, pickups.length);
        const renamed = renumberMultiPointCodes([...pickups, added], drops);
        onChangePickupsAndDrops(renamed.pickups, renamed.drops);
    };

    const removePickup = (pickupIndex: number) => {
        if (pickups.length <= 1) {
            return;
        }
        const removedKey = pickups[pickupIndex]._key;
        const remaining = pickups.filter((_, i) => i !== pickupIndex);
        const fallbackKey = remaining[0]?._key ?? '';
        const cleanedDrops = drops.map((drop) => ({
            ...drop,
            allocations: drop.allocations.map((a) =>
                a.pickup_key === removedKey
                    ? { ...a, pickup_key: fallbackKey }
                    : a,
            ),
        }));
        const renamed = renumberMultiPointCodes(remaining, cleanedDrops);
        onChangePickupsAndDrops(renamed.pickups, renamed.drops);
    };

    const updatePickup = (
        index: number,
        patch: Partial<MultiPointPickupDraft>,
    ) => {
        const nextPickups = pickups.map((p, i) =>
            i === index ? { ...p, ...patch } : p,
        );
        // Sync pickup goods type onto linked allocations lacking goods type.
        const targetKey = pickups[index]._key;
        const nextDrops =
            patch.goods_type_id !== undefined
                ? drops.map((d) => ({
                      ...d,
                      allocations: d.allocations.map((a) =>
                          a.pickup_key === targetKey && !a.goods_type_id
                              ? {
                                    ...a,
                                    goods_type_id: patch.goods_type_id ?? '',
                                }
                              : a,
                      ),
                  }))
                : drops;

        onChangePickupsAndDrops(nextPickups, nextDrops);
    };

    const addDrop = () => {
        const defaultPickup = pickups[0];
        const added = emptyMultiPointDrop(
            drops.length,
            defaultPickup?._key ?? '',
            {
                allocations: [
                    emptyMultiPointAllocation({
                        pickup_key: defaultPickup?._key ?? '',
                        goods_type_id: defaultPickup?.goods_type_id ?? '',
                    }),
                ],
            },
        );
        const renamed = renumberMultiPointCodes(pickups, [...drops, added]);
        onChangePickupsAndDrops(renamed.pickups, renamed.drops);
    };

    const removeDrop = (dropIndex: number) => {
        if (drops.length <= 1) {
            return;
        }
        const remaining = drops.filter((_, i) => i !== dropIndex);
        const renamed = renumberMultiPointCodes(pickups, remaining);
        onChangePickupsAndDrops(renamed.pickups, renamed.drops);
    };

    const updateDrop = (
        dropIndex: number,
        patch: Partial<MultiPointDropDraft>,
    ) => {
        const nextDrops = drops.map((d, i) =>
            i === dropIndex ? { ...d, ...patch } : d,
        );
        onChangePickupsAndDrops(pickups, nextDrops);
    };

    const addAllocation = (dropIndex: number) => {
        const drop = drops[dropIndex];
        const usedKeys = new Set(drop.allocations.map((a) => a.pickup_key));
        const unusedPickup =
            pickups.find((p) => !usedKeys.has(p._key)) ?? pickups[0];
        if (!unusedPickup) {
            return;
        }
        const newAlloc = emptyMultiPointAllocation({
            pickup_key: unusedPickup._key,
            goods_type_id: unusedPickup.goods_type_id,
        });
        updateDrop(dropIndex, {
            allocations: [...drop.allocations, newAlloc],
        });
    };

    const removeAllocation = (dropIndex: number, allocIndex: number) => {
        const drop = drops[dropIndex];
        if (drop.allocations.length <= 1) {
            return;
        }
        updateDrop(dropIndex, {
            allocations: drop.allocations.filter((_, i) => i !== allocIndex),
        });
    };

    const updateAllocation = (
        dropIndex: number,
        allocIndex: number,
        patch: Partial<MultiPointAllocationDraft>,
        syncSource?: 'actual_weight' | 'match_actual' | 'other',
    ) => {
        const drop = drops[dropIndex];
        const nextAllocs = drop.allocations.map((a, i) => {
            if (i !== allocIndex) {
                return a;
            }
            const nextPatch: Partial<MultiPointAllocationDraft> = { ...patch };
            if (
                patch.pickup_key !== undefined &&
                patch.pickup_key !== a.pickup_key
            ) {
                const target = pickups.find((p) => p._key === patch.pickup_key);
                if (target && !a.goods_type_id) {
                    nextPatch.goods_type_id = target.goods_type_id;
                }
            }
            return syncSource
                ? syncAllocationGoods(a, nextPatch, syncSource)
                : { ...a, ...nextPatch };
        });
        updateDrop(dropIndex, { allocations: nextAllocs });
    };

    const syncGstPayableByAcrossAllocations = (
        patch: Partial<
            Pick<
                MultiPointAllocationDraft,
                | 'gst_payable_by_selection'
                | 'gst_payable_by_party_id'
                | 'gst_payable_by_party_name'
            >
        >,
    ) => {
        onChangePickupsAndDrops(
            pickups,
            drops.map((drop) => ({
                ...drop,
                allocations: drop.allocations.map((allocation) => ({
                    ...allocation,
                    ...patch,
                })),
            })),
        );
    };

    const pickupOptionsForAlloc = (
        drop: MultiPointDropDraft,
        currentAlloc: MultiPointAllocationDraft,
    ) => {
        const selectedElsewhere = new Set(
            drop.allocations
                .filter((a) => a._key !== currentAlloc._key && a.pickup_key)
                .map((a) => a.pickup_key),
        );
        return pickups
            .filter(
                (p) =>
                    !selectedElsewhere.has(p._key) ||
                    p._key === currentAlloc.pickup_key,
            )
            .map((p) => {
                const bal = balance.perPickup.find(
                    (b) => b.pickup_key === p._key,
                );
                const rem = bal ? bal.remainingMt : 0;
                const w = parseNumeric(p.weight) ?? 0;
                return {
                    key: p._key,
                    label: `${p.pickup_code} · ${stationName(p.station_id)} · ${Number(w.toFixed(3))}t (rem ${Number(rem.toFixed(3))})`,
                };
            });
    };

    return (
        <section
            ref={sectionRef}
            className="lrf-section ownfleet-legacy-root"
            data-testid="ownfleet-multi-point-section"
        >
            <input type="hidden" name="multi_point_mode" value="builder" />
            <input
                type="hidden"
                name="from_station_id"
                value={firstPickupStationId}
            />
            <input
                type="hidden"
                name="to_station_id"
                value={firstDropStationId}
            />
            <input
                type="hidden"
                name="consignor_party_id"
                value={pickups[0]?.consignor_party_id ?? ''}
            />
            <input
                type="hidden"
                name="consignee_party_id"
                value={drops[0]?.consignee_party_id ?? ''}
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
                                Pickups &amp; Drops
                            </h2>
                            <span className="trf-route-type-badge trf-route-type-badge--multi">
                                <GitFork className="size-3" aria-hidden />
                                Multi-Point
                            </span>
                        </div>
                        <p className="lrf-section__desc">
                            Add pickups and drops — link each drop to one or
                            more pickups
                        </p>
                    </div>
                </div>

                <div className="lrf-section__head-right">
                    <div className="trf-route-actions">
                        <button
                            type="button"
                            onClick={addDrop}
                            data-testid="mp-add-drop"
                            className="trf-head-btn trf-head-btn--ghost"
                        >
                            <span>Add Drop</span>
                        </button>
                        <button
                            type="button"
                            onClick={addPickup}
                            data-testid="mp-add-pickup"
                            className="trf-head-btn trf-head-btn--solid"
                        >
                            <Plus className="size-3.5" aria-hidden />
                            <span>Add Pickup</span>
                        </button>
                    </div>
                </div>
            </div>

            <div className="lrf-section__body tmp-builder">
                {/* Legacy Balance Bar */}
                <div
                    className={cn(
                        'trf-alert justify-between',
                        balance.remainingMt < -0.0005
                            ? 'trf-alert--danger'
                            : balance.remainingMt > 0.0005
                              ? 'trf-alert--warn'
                              : balance.isBalanced
                                ? 'trf-alert--info'
                                : 'trf-alert--info',
                    )}
                    data-testid="mp-balance-bar"
                >
                    <div className="flex items-center gap-2">
                        {balance.remainingMt < -0.0005 ||
                        balance.remainingMt > 0.0005 ? (
                            <AlertTriangle
                                className="size-4 shrink-0"
                                aria-hidden
                            />
                        ) : balance.isBalanced ? (
                            <CheckCircle2
                                className="size-4 shrink-0 text-emerald-700"
                                aria-hidden
                            />
                        ) : (
                            <Info className="size-4 shrink-0" aria-hidden />
                        )}
                        <span>
                            Pickup {Number(balance.totalPickupMt.toFixed(3))}{' '}
                            ton · Allocated{' '}
                            {Number(balance.totalAllocatedMt.toFixed(3))} ton ·
                            Remaining {Number(balance.remainingMt.toFixed(3))}{' '}
                            ton. Link each drop to one or more pickups with
                            weight.
                        </span>
                    </div>
                    <span className="rounded-full bg-white/80 px-2.5 py-0.5 text-[11px] font-semibold text-slate-700">
                        1 Bilty · {balance.generatedBilties.length}{' '}
                        {balance.generatedBilties.length === 1
                            ? 'Allocation'
                            : 'Allocations'}
                    </span>
                </div>

                {/* PICKUPS */}
                <h3 className="tmp-section-title">PICKUPS</h3>
                {pickups.map((pickup, pIdx) => {
                    const pBal = balance.perPickup.find(
                        (b) => b.pickup_key === pickup._key,
                    );
                    const pickupWt = parseNumeric(pickup.weight) ?? 0;
                    const remWt = pBal ? pBal.remainingMt : pickupWt;

                    return (
                        <div
                            key={pickup._key}
                            className="tmp-card"
                            data-testid={`mp-pickup-${pIdx}`}
                        >
                            <input
                                type="hidden"
                                name={`multi_point_pickups[${pIdx}][pickup_code]`}
                                value={pickup.pickup_code}
                            />
                            <input
                                type="hidden"
                                name={`multi_point_pickups[${pIdx}][weight]`}
                                value={mtToKg(pickup.weight)}
                            />

                            <div className="tmp-pickup__header">
                                <div className="tmp-pickup__title">
                                    <span className="tmp-pickup__code">
                                        {pickup.pickup_code}
                                    </span>
                                    <span className="tmp-pickup__meta">
                                        Weight {Number(pickupWt.toFixed(3))} ton
                                        · Remaining {Number(remWt.toFixed(3))}{' '}
                                        ton
                                    </span>
                                </div>
                                <button
                                    type="button"
                                    disabled={pickups.length <= 1}
                                    onClick={() => removePickup(pIdx)}
                                    className="trf-leg__station-clear"
                                    title={`Remove ${pickup.pickup_code}`}
                                >
                                    <X className="size-3.5" aria-hidden />
                                </button>
                            </div>

                            <div className="tmp-fields tmp-fields--pickup">
                                {/* 1. Station* */}
                                <div className="trf-lf">
                                    {renderStationCombobox(
                                        `mp_pickup_${pIdx}_station`,
                                        `multi_point_pickups[${pIdx}][station_id]`,
                                        'Station',
                                        pickup.station_id,
                                        (stationId) =>
                                            updatePickup(pIdx, {
                                                station_id: stationId,
                                            }),
                                        errors[
                                            `multi_point_pickups.${pIdx}.station_id`
                                        ],
                                        canQuickCreateStations &&
                                            onQuickCreateStation
                                            ? () =>
                                                  onQuickCreateStation((id) =>
                                                      updatePickup(pIdx, {
                                                          station_id: id,
                                                      }),
                                                  )
                                            : undefined,
                                    )}
                                </div>

                                {/* 2. Consignor */}
                                <div className="trf-lf">
                                    <SearchablePartySelect
                                        id={`mp_pickup_${pIdx}_consignor`}
                                        name={`multi_point_pickups[${pIdx}][consignor_party_id]`}
                                        label="Consignor"
                                        options={consignors}
                                        searchUrl={partiesOptionsUrl}
                                        role="consignor"
                                        createStoreUrl={partiesStoreUrl}
                                        createHref={partiesCreateUrl}
                                        createLabel="Add"
                                        createRole="consignor"
                                        value={pickup.consignor_party_id}
                                        onValueChange={(nextId) =>
                                            updatePickup(pIdx, {
                                                consignor_party_id: nextId,
                                            })
                                        }
                                        emptyMessage="Select consignor"
                                    />
                                </div>

                                {/* 3. Goods* */}
                                <div className="trf-lf">
                                    <SearchableCombobox
                                        id={`mp_pickup_${pIdx}_goods`}
                                        name={`multi_point_pickups[${pIdx}][goods_type_id]`}
                                        label="Goods"
                                        options={goodsTypeOptions}
                                        value={pickup.goods_type_id}
                                        onValueChange={(nextId) =>
                                            updatePickup(pIdx, {
                                                goods_type_id: nextId,
                                            })
                                        }
                                        required
                                        clearable={false}
                                        placeholder="Search and select goods..."
                                        emptyMessage="No goods types available."
                                        addAction={
                                            canQuickCreateCatalogues &&
                                            onQuickCreateCatalogue
                                                ? {
                                                      label: 'Add',
                                                      onClick: () =>
                                                          onQuickCreateCatalogue(
                                                              'goods',
                                                              (id) =>
                                                                  updatePickup(
                                                                      pIdx,
                                                                      {
                                                                          goods_type_id:
                                                                              id,
                                                                      },
                                                                  ),
                                                          ),
                                                  }
                                                : undefined
                                        }
                                    />
                                    <input
                                        type="hidden"
                                        name={`multi_point_pickups[${pIdx}][goods_description]`}
                                        value={pickup.goods_description}
                                    />
                                </div>

                                {/* 4. Weight (t)* */}
                                <div className="trf-lf">
                                    <div className="trf-field-head">
                                        <label
                                            htmlFor={`mp_pickup_${pIdx}_weight`}
                                            className="trf-lf__lbl"
                                        >
                                            Weight (t)
                                            <span className="trf-pf__req">
                                                *
                                            </span>
                                        </label>
                                    </div>
                                    <input
                                        id={`mp_pickup_${pIdx}_weight`}
                                        type="text"
                                        inputMode="decimal"
                                        placeholder="0"
                                        required
                                        value={pickup.weight}
                                        onChange={(e) =>
                                            updatePickup(pIdx, {
                                                weight: sanitizeDecimalDraft(
                                                    e.target.value,
                                                ),
                                            })
                                        }
                                        onBlur={(e) =>
                                            updatePickup(pIdx, {
                                                weight: normalizeEditableDecimal(
                                                    e.target.value,
                                                    3,
                                                ),
                                            })
                                        }
                                        className="trf-input"
                                    />
                                    <InputError
                                        message={
                                            errors[
                                                `multi_point_pickups.${pIdx}.weight`
                                            ]
                                        }
                                    />
                                </div>

                                {/* 5. Date */}
                                <div className="trf-lf">
                                    <div className="trf-field-head">
                                        <label
                                            htmlFor={`mp_pickup_${pIdx}_date`}
                                            className="trf-lf__lbl"
                                        >
                                            Date
                                        </label>
                                    </div>
                                    <input
                                        id={`mp_pickup_${pIdx}_date`}
                                        name={`multi_point_pickups[${pIdx}][pickup_date]`}
                                        type="date"
                                        value={pickup.pickup_date}
                                        required
                                        onChange={(e) =>
                                            updatePickup(pIdx, {
                                                pickup_date: e.target.value,
                                            })
                                        }
                                        className="trf-input"
                                    />
                                </div>
                            </div>
                        </div>
                    );
                })}

                {/* DROPS */}
                <h3 className="tmp-section-title mt-2">DROPS</h3>
                {drops.map((drop, dIdx) => {
                    const dropTotal = balance.dropTotals[dIdx] ?? {
                        weightMt: 0,
                        freight: 0,
                    };

                    return (
                        <div
                            key={drop._key}
                            className="tmp-card tmp-drop-card"
                            data-testid={`mp-drop-${dIdx}`}
                        >
                            <input
                                type="hidden"
                                name={`multi_point_drops[${dIdx}][drop_code]`}
                                value={drop.drop_code}
                            />

                            <div className="tmp-pickup__header">
                                <div className="tmp-pickup__title">
                                    <span className="tmp-pickup__code tmp-pickup__code--drop">
                                        {drop.drop_code}
                                    </span>
                                    <span className="tmp-pickup__meta">
                                        Total{' '}
                                        {Number(dropTotal.weightMt.toFixed(3))}{' '}
                                        ton · Freight{' '}
                                        {mayViewFreight
                                            ? formatAmount(dropTotal.freight)
                                            : 'Restricted'}
                                    </span>
                                </div>
                                <button
                                    type="button"
                                    disabled={drops.length <= 1}
                                    onClick={() => removeDrop(dIdx)}
                                    className="trf-leg__station-clear"
                                    title={`Remove ${drop.drop_code}`}
                                >
                                    <X className="size-3.5" aria-hidden />
                                </button>
                            </div>

                            <div className="tmp-fields tmp-fields--drop">
                                {/* Station* */}
                                <div className="trf-lf">
                                    {renderStationCombobox(
                                        `mp_drop_${dIdx}_station`,
                                        `multi_point_drops[${dIdx}][station_id]`,
                                        'Station',
                                        drop.station_id,
                                        (stationId) =>
                                            updateDrop(dIdx, {
                                                station_id: stationId,
                                            }),
                                        errors[
                                            `multi_point_drops.${dIdx}.station_id`
                                        ],
                                        canQuickCreateStations &&
                                            onQuickCreateStation
                                            ? () =>
                                                  onQuickCreateStation((id) =>
                                                      updateDrop(dIdx, {
                                                          station_id: id,
                                                      }),
                                                  )
                                            : undefined,
                                    )}
                                </div>

                                {/* Consignee */}
                                <div className="trf-lf">
                                    <SearchablePartySelect
                                        id={`mp_drop_${dIdx}_consignee`}
                                        name={`multi_point_drops[${dIdx}][consignee_party_id]`}
                                        label="Consignee"
                                        options={consignees}
                                        searchUrl={partiesOptionsUrl}
                                        role="consignee"
                                        createStoreUrl={partiesStoreUrl}
                                        createHref={partiesCreateUrl}
                                        createLabel="Add"
                                        createRole="consignee"
                                        value={drop.consignee_party_id}
                                        onValueChange={(nextId) =>
                                            updateDrop(dIdx, {
                                                consignee_party_id: nextId,
                                            })
                                        }
                                        emptyMessage="Select consignee"
                                    />
                                </div>
                            </div>

                            {dIdx === 0 &&
                            drops[0]?.allocations[0] !== undefined ? (
                                <div
                                    className="trf-lf"
                                    data-testid="multi-point-gst-payable-by"
                                >
                                    <GstPayableByFields
                                        applicable
                                        visible
                                        options={gstPayableByOptions}
                                        selection={
                                            drops[0].allocations[0]
                                                .gst_payable_by_selection ||
                                            'automatic'
                                        }
                                        partyId={
                                            drops[0].allocations[0]
                                                .gst_payable_by_party_id
                                        }
                                        searchUrl={partiesOptionsUrl}
                                        selectionName="multi_point_drops[0][allocations][0][gst_payable_by_selection]"
                                        partyName="multi_point_drops[0][allocations][0][gst_payable_by_party_id]"
                                        idPrefix="mp_alloc_0_0_gst_payable_by"
                                        errors={{
                                            'multi_point_drops[0][allocations][0][gst_payable_by_selection]':
                                                errors[
                                                    'multi_point_drops.0.allocations.0.gst_payable_by_selection'
                                                ] ?? '',
                                            'multi_point_drops[0][allocations][0][gst_payable_by_party_id]':
                                                errors[
                                                    'multi_point_drops.0.allocations.0.gst_payable_by_party_id'
                                                ] ?? '',
                                        }}
                                        onSelectionChange={(next) =>
                                            syncGstPayableByAcrossAllocations({
                                                gst_payable_by_selection: next,
                                                gst_payable_by_party_id:
                                                    next === 'other'
                                                        ? drops[0]
                                                              .allocations[0]
                                                              .gst_payable_by_party_id
                                                        : '',
                                                gst_payable_by_party_name:
                                                    next === 'other'
                                                        ? drops[0]
                                                              .allocations[0]
                                                              .gst_payable_by_party_name
                                                        : '',
                                            })
                                        }
                                        onPartyChange={(nextId) =>
                                            syncGstPayableByAcrossAllocations({
                                                gst_payable_by_party_id: nextId,
                                            })
                                        }
                                        onPartySelected={(party) =>
                                            syncGstPayableByAcrossAllocations({
                                                gst_payable_by_party_id:
                                                    party?.id ?? '',
                                                gst_payable_by_party_name:
                                                    party?.name ?? '',
                                            })
                                        }
                                    />
                                </div>
                            ) : null}

                            {/* From pickups* allocations */}
                            <div className="tmp-allocations">
                                <div className="tmp-allocations__head">
                                    <span className="tmp-allocations__title">
                                        From pickups
                                        <span className="trf-pf__req">*</span>
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => addAllocation(dIdx)}
                                        disabled={
                                            drop.allocations.length >=
                                            pickups.length
                                        }
                                        data-testid={`mp-drop-${dIdx}-add-alloc`}
                                        className="trf-head-btn trf-head-btn--ghost h-7 min-h-7 px-2.5 text-xs"
                                    >
                                        <Plus className="size-3" aria-hidden />
                                        <span>Add pickup source</span>
                                    </button>
                                </div>

                                {drop.allocations.map((alloc, aIdx) => {
                                    const pIndex =
                                        pickupIndexMap.get(alloc.pickup_key) ??
                                        0;
                                    const targetPickup = pickups[pIndex];
                                    const pickupOpts = pickupOptionsForAlloc(
                                        drop,
                                        alloc,
                                    );
                                    const useRate =
                                        alloc.freight_rate_type !==
                                        'fixed_amount';
                                    const previewFreight =
                                        computeFreightPreview(alloc) ?? 0;

                                    return (
                                        <div
                                            key={alloc._key}
                                            className="tmp-allocation"
                                            data-testid={`mp-drop-${dIdx}-alloc-${aIdx}`}
                                        >
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][pickup_index]`}
                                                value={String(pIndex)}
                                            />
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][pickup_code]`}
                                                value={
                                                    targetPickup?.pickup_code ??
                                                    'P001'
                                                }
                                            />
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][goods_type_id]`}
                                                value={
                                                    alloc.goods_type_id ||
                                                    targetPickup?.goods_type_id ||
                                                    ''
                                                }
                                            />
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][goods_description]`}
                                                value={
                                                    alloc.goods_description ||
                                                    targetPickup?.goods_description ||
                                                    ''
                                                }
                                            />
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][actual_weight]`}
                                                value={mtToKg(
                                                    alloc.actual_weight,
                                                )}
                                            />
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][charged_weight]`}
                                                value={mtToKg(
                                                    alloc.actual_weight,
                                                )}
                                            />
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][freight_rate_type]`}
                                                value={alloc.freight_rate_type}
                                            />
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][rate_semantics]`}
                                                value={
                                                    alloc.rate_semantics ||
                                                    'weight_mt'
                                                }
                                            />
                                            <input
                                                type="hidden"
                                                name={`multi_point_drops[${dIdx}][allocations][${aIdx}][freight_rate]`}
                                                value={alloc.freight_rate}
                                            />

                                            {/* Line 1: Pickup* | Weight (t)* | Rate (₹/t) | Freight (₹) | × */}
                                            <div className="tmp-allocation__line tmp-allocation__line--primary">
                                                <div className="trf-lf">
                                                    <label
                                                        htmlFor={`mp_alloc_${dIdx}_${aIdx}_pickup`}
                                                        className="trf-lf__lbl"
                                                    >
                                                        Pickup
                                                        <span className="trf-pf__req">
                                                            *
                                                        </span>
                                                    </label>
                                                    <select
                                                        id={`mp_alloc_${dIdx}_${aIdx}_pickup`}
                                                        value={alloc.pickup_key}
                                                        required
                                                        onChange={(e) =>
                                                            updateAllocation(
                                                                dIdx,
                                                                aIdx,
                                                                {
                                                                    pickup_key:
                                                                        e.target
                                                                            .value,
                                                                },
                                                            )
                                                        }
                                                        className="trf-input"
                                                    >
                                                        {pickupOpts.map(
                                                            (opt) => (
                                                                <option
                                                                    key={
                                                                        opt.key
                                                                    }
                                                                    value={
                                                                        opt.key
                                                                    }
                                                                >
                                                                    {opt.label}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>

                                                <div className="trf-lf">
                                                    <label
                                                        htmlFor={`mp_alloc_${dIdx}_${aIdx}_actual_wt`}
                                                        className="trf-lf__lbl"
                                                    >
                                                        Weight (t)
                                                        <span className="trf-pf__req">
                                                            *
                                                        </span>
                                                    </label>
                                                    <input
                                                        id={`mp_alloc_${dIdx}_${aIdx}_actual_wt`}
                                                        type="text"
                                                        inputMode="decimal"
                                                        placeholder="0"
                                                        required
                                                        value={
                                                            alloc.actual_weight
                                                        }
                                                        onChange={(e) => {
                                                            const wt =
                                                                sanitizeDecimalDraft(
                                                                    e.target
                                                                        .value,
                                                                );
                                                            updateAllocation(
                                                                dIdx,
                                                                aIdx,
                                                                {
                                                                    actual_weight:
                                                                        wt,
                                                                    charged_weight:
                                                                        wt,
                                                                },
                                                                'match_actual',
                                                            );
                                                        }}
                                                        onBlur={(e) => {
                                                            const wt =
                                                                normalizeEditableDecimal(
                                                                    e.target
                                                                        .value,
                                                                    3,
                                                                );
                                                            updateAllocation(
                                                                dIdx,
                                                                aIdx,
                                                                {
                                                                    actual_weight:
                                                                        wt,
                                                                    charged_weight:
                                                                        wt,
                                                                },
                                                                'match_actual',
                                                            );
                                                        }}
                                                        className="trf-input"
                                                    />
                                                </div>

                                                <div className="trf-lf">
                                                    <label
                                                        htmlFor={`mp_alloc_${dIdx}_${aIdx}_rate`}
                                                        className="trf-lf__lbl"
                                                    >
                                                        Rate (₹/t)
                                                    </label>
                                                    <input
                                                        id={`mp_alloc_${dIdx}_${aIdx}_rate`}
                                                        type="text"
                                                        inputMode="decimal"
                                                        placeholder="0.00"
                                                        disabled={
                                                            !mayViewFreight
                                                        }
                                                        value={
                                                            useRate &&
                                                            mayViewFreight
                                                                ? alloc.freight_rate ===
                                                                  '0'
                                                                    ? ''
                                                                    : alloc.freight_rate
                                                                : ''
                                                        }
                                                        onChange={(e) => {
                                                            const r =
                                                                sanitizeDecimalDraft(
                                                                    e.target
                                                                        .value,
                                                                );
                                                            updateAllocation(
                                                                dIdx,
                                                                aIdx,
                                                                {
                                                                    freight_rate_type:
                                                                        'per_charged_weight',
                                                                    freight_rate:
                                                                        r ||
                                                                        '0',
                                                                },
                                                                'other',
                                                            );
                                                        }}
                                                        onBlur={(e) => {
                                                            const r =
                                                                normalizeEditableDecimal(
                                                                    e.target
                                                                        .value,
                                                                    2,
                                                                );
                                                            updateAllocation(
                                                                dIdx,
                                                                aIdx,
                                                                {
                                                                    freight_rate_type:
                                                                        'per_charged_weight',
                                                                    freight_rate:
                                                                        r ||
                                                                        '0',
                                                                },
                                                                'other',
                                                            );
                                                        }}
                                                        className="trf-input"
                                                    />
                                                </div>

                                                <div className="trf-lf trf-lf--freight">
                                                    <label
                                                        htmlFor={`mp_alloc_${dIdx}_${aIdx}_freight`}
                                                        className="trf-lf__lbl"
                                                    >
                                                        Freight (₹)
                                                    </label>
                                                    <div className="trf-num-field trf-num-field--prefix">
                                                        <span className="trf-num-field__prefix">
                                                            ₹
                                                        </span>
                                                        <input
                                                            id={`mp_alloc_${dIdx}_${aIdx}_freight`}
                                                            type="text"
                                                            inputMode="decimal"
                                                            placeholder="0"
                                                            disabled={
                                                                !mayViewFreight
                                                            }
                                                            value={
                                                                !mayViewFreight
                                                                    ? 'Restricted'
                                                                    : useRate
                                                                      ? previewFreight >
                                                                        0
                                                                          ? String(
                                                                                Math.round(
                                                                                    previewFreight *
                                                                                        100,
                                                                                ) /
                                                                                    100,
                                                                            )
                                                                          : ''
                                                                      : alloc.freight_rate ===
                                                                          '0'
                                                                        ? ''
                                                                        : alloc.freight_rate
                                                            }
                                                            onChange={(e) => {
                                                                const f =
                                                                    sanitizeDecimalDraft(
                                                                        e.target
                                                                            .value,
                                                                    );
                                                                updateAllocation(
                                                                    dIdx,
                                                                    aIdx,
                                                                    {
                                                                        freight_rate_type:
                                                                            'fixed_amount',
                                                                        freight_rate:
                                                                            f ||
                                                                            '0',
                                                                    },
                                                                );
                                                            }}
                                                            onBlur={(e) => {
                                                                const f =
                                                                    normalizeEditableDecimal(
                                                                        e.target
                                                                            .value,
                                                                        2,
                                                                    );
                                                                updateAllocation(
                                                                    dIdx,
                                                                    aIdx,
                                                                    {
                                                                        freight_rate_type:
                                                                            'fixed_amount',
                                                                        freight_rate:
                                                                            f ||
                                                                            '0',
                                                                    },
                                                                );
                                                            }}
                                                            className="trf-input"
                                                        />
                                                    </div>
                                                </div>

                                                <button
                                                    type="button"
                                                    disabled={
                                                        drop.allocations
                                                            .length <= 1
                                                    }
                                                    onClick={() =>
                                                        removeAllocation(
                                                            dIdx,
                                                            aIdx,
                                                        )
                                                    }
                                                    className="trf-leg__station-clear mb-1"
                                                    title="Remove pickup source"
                                                >
                                                    <X
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                </button>
                                            </div>

                                            {/* Line 2: Distance | Packages | E-way bill | E-way expiry | Goods/declared value */}
                                            <EwaybillLookup
                                                ewbNumber={alloc.ewb_number}
                                                validUntil={alloc.ewb_expiry}
                                                onApply={(dates) => {
                                                    if (dates.valid_until) {
                                                        updateAllocation(
                                                            dIdx,
                                                            aIdx,
                                                            {
                                                                ewb_expiry:
                                                                    dates.valid_until,
                                                            },
                                                        );
                                                    }
                                                }}
                                            >
                                                {({ fetchButton, panel }) => (
                                                    <div className="space-y-2">
                                                        <div className="tmp-allocation__line tmp-allocation__line--cargo">
                                                            <div className="trf-lf">
                                                                <label className="trf-lf__lbl">
                                                                    Distance
                                                                    (km)
                                                                </label>
                                                                <input
                                                                    type="text"
                                                                    inputMode="decimal"
                                                                    placeholder="0"
                                                                    name={`multi_point_drops[${dIdx}][allocations][${aIdx}][distance]`}
                                                                    value={
                                                                        alloc.distance
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) =>
                                                                        updateAllocation(
                                                                            dIdx,
                                                                            aIdx,
                                                                            {
                                                                                distance:
                                                                                    sanitizeDecimalDraft(
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    ),
                                                                            },
                                                                        )
                                                                    }
                                                                    onBlur={(
                                                                        e,
                                                                    ) =>
                                                                        updateAllocation(
                                                                            dIdx,
                                                                            aIdx,
                                                                            {
                                                                                distance:
                                                                                    normalizeEditableDecimal(
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                        1,
                                                                                    ),
                                                                            },
                                                                        )
                                                                    }
                                                                    className="trf-input"
                                                                />
                                                            </div>

                                                            <div className="trf-lf">
                                                                <label className="trf-lf__lbl">
                                                                    Packages
                                                                </label>
                                                                <input
                                                                    type="text"
                                                                    inputMode="numeric"
                                                                    placeholder="0"
                                                                    name={`multi_point_drops[${dIdx}][allocations][${aIdx}][package_count]`}
                                                                    value={
                                                                        alloc.package_count
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) =>
                                                                        updateAllocation(
                                                                            dIdx,
                                                                            aIdx,
                                                                            {
                                                                                package_count:
                                                                                    e.target.value.replace(
                                                                                        /\D/g,
                                                                                        '',
                                                                                    ),
                                                                            },
                                                                        )
                                                                    }
                                                                    className="trf-input"
                                                                />
                                                            </div>

                                                            <div className="trf-lf">
                                                                <label className="trf-lf__lbl">
                                                                    E-way bill
                                                                </label>
                                                                <div className="flex items-center gap-2">
                                                                    <input
                                                                        type="text"
                                                                        placeholder="E-way bill no."
                                                                        name={`multi_point_drops[${dIdx}][allocations][${aIdx}][ewb_number]`}
                                                                        value={
                                                                            alloc.ewb_number
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            updateAllocation(
                                                                                dIdx,
                                                                                aIdx,
                                                                                {
                                                                                    ewb_number:
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                },
                                                                            )
                                                                        }
                                                                        className="trf-input"
                                                                    />
                                                                    {
                                                                        fetchButton
                                                                    }
                                                                </div>
                                                            </div>

                                                            <div className="trf-lf">
                                                                <label className="trf-lf__lbl">
                                                                    E-way expiry
                                                                </label>
                                                                <input
                                                                    type="date"
                                                                    name={`multi_point_drops[${dIdx}][allocations][${aIdx}][ewb_expiry]`}
                                                                    value={
                                                                        alloc.ewb_expiry
                                                                    }
                                                                    onChange={(
                                                                        e,
                                                                    ) =>
                                                                        updateAllocation(
                                                                            dIdx,
                                                                            aIdx,
                                                                            {
                                                                                ewb_expiry:
                                                                                    e
                                                                                        .target
                                                                                        .value,
                                                                            },
                                                                        )
                                                                    }
                                                                    className="trf-input"
                                                                />
                                                            </div>

                                                            <div className="trf-lf">
                                                                <label className="trf-lf__lbl">
                                                                    Goods /
                                                                    declared
                                                                    value (₹)
                                                                </label>
                                                                <div className="trf-num-field trf-num-field--prefix">
                                                                    <span className="trf-num-field__prefix">
                                                                        ₹
                                                                    </span>
                                                                    <input
                                                                        type="text"
                                                                        inputMode="decimal"
                                                                        placeholder="0.00"
                                                                        name={`multi_point_drops[${dIdx}][allocations][${aIdx}][goods_value]`}
                                                                        value={
                                                                            alloc.goods_value
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            updateAllocation(
                                                                                dIdx,
                                                                                aIdx,
                                                                                {
                                                                                    goods_value:
                                                                                        sanitizeDecimalDraft(
                                                                                            e
                                                                                                .target
                                                                                                .value,
                                                                                        ),
                                                                                },
                                                                            )
                                                                        }
                                                                        onBlur={(
                                                                            e,
                                                                        ) =>
                                                                            updateAllocation(
                                                                                dIdx,
                                                                                aIdx,
                                                                                {
                                                                                    goods_value:
                                                                                        normalizeEditableDecimal(
                                                                                            e
                                                                                                .target
                                                                                                .value,
                                                                                            2,
                                                                                        ),
                                                                                },
                                                                            )
                                                                        }
                                                                        className="trf-input"
                                                                    />
                                                                </div>
                                                            </div>
                                                        </div>
                                                        {panel}
                                                    </div>
                                                )}
                                            </EwaybillLookup>
                                            {dIdx === 0 && aIdx === 0 ? null : (
                                                <>
                                                    <input
                                                        type="hidden"
                                                        name={`multi_point_drops[${dIdx}][allocations][${aIdx}][gst_payable_by_selection]`}
                                                        value={
                                                            alloc.gst_payable_by_selection ||
                                                            'automatic'
                                                        }
                                                    />
                                                    <input
                                                        type="hidden"
                                                        name={`multi_point_drops[${dIdx}][allocations][${aIdx}][gst_payable_by_party_id]`}
                                                        value={
                                                            alloc.gst_payable_by_party_id
                                                        }
                                                    />
                                                </>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    );
                })}
            </div>
        </section>
    );
}
