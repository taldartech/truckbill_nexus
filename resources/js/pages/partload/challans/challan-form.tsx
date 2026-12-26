import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, Link, router } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
} from '@/lib/create-form-draft';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    PartloadChallanConfirmationDialog,
    type PartloadChallanFormReview,
} from '@/components/partload/partload-challan-dialogs';
import { freightTermLabel } from '@/components/partload/partload-freight-term';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import {
    SearchableStationSelect,
    type StationSelectOption,
} from '@/components/searchable-station-select';
import {
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { NumericInput } from '@/components/numeric-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import {
    PartloadBiltyFormActions,
    PartloadBiltyFormSection,
} from '@/pages/partload/bilties/partload-bilty-form-sections';
import {
    formatAmount,
    formatWeightKg,
    formatQuantity,
} from '@/lib/display-format';

const ADD_FOR_ALL = '__all__';

type DetailLine = {
    lineId: string;
    optionKey: string;
};

type PoolRow = Eligible & {
    optionKey: string;
};

function newLineId(): string {
    return `line-${crypto.randomUUID()}`;
}

function emptyLine(): DetailLine {
    return { lineId: newLineId(), optionKey: '' };
}

function linesFromBiltyIds(ids: string[]): DetailLine[] {
    if (ids.length === 0) {
        return [emptyLine()];
    }

    return [
        ...ids.map((id) => ({
            lineId: newLineId(),
            optionKey: id,
        })),
        emptyLine(),
    ];
}

function lineTypeLabel(row: Eligible): 'Booking' | 'Crossing' {
    return row.is_transshipment ? 'Crossing' : 'Booking';
}

function consigneeDisplay(row: Eligible): string {
    const consignee = row.consignee_name?.trim();

    if (consignee) {
        return consignee;
    }

    return row.billing_customer_name ?? '—';
}

type StationOption = {
    id: string;
    name?: string | null;
    city?: string | null;
    state?: string | null;
};

type PartyOption = {
    id: string;
    name: string;
    city?: string | null;
    state?: string | null;
    contact_number?: string | null;
};

type Eligible = {
    id: string;
    lr_number: string | null;
    lr_date: string | null;
    billing_customer_name: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    packages: string;
    weight_kg: string;
    freight_total: string | null;
    freight_payment_term: string | null;
    freight_payment_term_label: string | null;
    to_station_id?: string | null;
    is_transshipment?: boolean;
    consignee_name?: string | null;
    goods_name?: string | null;
    source?: 'bilty' | 'inward';
    partload_inward_line_id?: string | null;
    cartage_amount?: string | null;
    gst_amount?: string | null;
};

function poolOptionKey(row: Eligible): string {
    if (row.source === 'inward' && row.partload_inward_line_id) {
        return `inward:${row.partload_inward_line_id}`;
    }

    return row.id;
}

function isInwardRow(row: Eligible): boolean {
    return (
        row.source === 'inward' ||
        row.id.startsWith('inward:') ||
        Boolean(row.partload_inward_line_id)
    );
}

export type ChallanDetailForEdit = {
    id: string;
    challan_number: string;
    challan_date: string | null;
    from_station_id: string | null;
    to_station_id: string | null;
    vehicle_id: string | null;
    driver_party_id: string | null;
    to_account_party_id: string | null;
    delivery_at_party_id: string | null;
    truck_freight: string | null;
    labour_charge: string | null;
    kat: string | null;
    home_delivery_charge: string | null;
    crossing_freight: string | null;
    cartage_dalali_pf: string | null;
    gst_amount: string | null;
    cash_received: string | null;
    cash_payment: string | null;
    remark: string | null;
};

export type PartloadChallanFormProps = {
    mode: 'create' | 'edit';
    challan?: ChallanDetailForEdit;
    selectedBiltyIds?: string[];
    eligibleBilties: Eligible[];
    stationOptions: StationOption[];
    vehicleOptions: VehicleSelectOption[];
    driverOptions: PartyOption[];
    toAccountPartyOptions?: PartyOption[];
    deliveryAtPartyOptions?: PartyOption[];
    permissions?: {
        can_create_masters?: boolean;
        can_quick_create_stations?: boolean;
        can_view_freight?: boolean;
        allowed_vehicle_ownerships?: string[];
    };
    filters?: {
        from_station_id?: string | null;
        to_station_id?: string | null;
    };
    urls: {
        store?: string;
        update?: string;
        show?: string;
        index: string;
        create?: string;
        stations_store?: string;
        vehicles_store?: string;
        vehicles_options?: string;
        parties_store?: string;
        parties_options?: string;
    };
};

function numVal(raw: string | null | undefined): number {
    if (raw === null || raw === undefined || raw === '') {
        return 0;
    }

    const parsed = Number.parseFloat(raw);
    return Number.isFinite(parsed) ? parsed : 0;
}

const FORM_ID = 'partload-challan-form';

type PartloadChallanCreateDraft = {
    lines: DetailLine[];
    challanDate: string;
    fromStationId: string;
    toStationId: string;
    vehicleId: string;
    driverPartyId: string;
    toAccountPartyId: string;
    deliveryAtPartyId: string;
    truckFreight: string;
    labourCharge: string;
    kat: string;
    homeDeliveryCharge: string;
    crossingFreight: string;
    cartageDalaliPf: string;
    gstAmount: string;
    cashReceived: string;
    cashPayment: string;
    remark: string;
};

const CHALLAN_COMPARISON_FIELDS: { key: string; label: string }[] = [
    { key: 'challanDate', label: 'Challan Date' },
    { key: 'fromStation', label: 'From Station' },
    { key: 'toStation', label: 'To Station' },
    { key: 'vehicle', label: 'Vehicle' },
    { key: 'driver', label: 'Driver' },
    { key: 'toAccount', label: 'To Account (Settlement)' },
    { key: 'deliveryAt', label: 'Delivery At' },
    { key: 'truckFreight', label: 'Truck Freight' },
    { key: 'labourCharge', label: 'Labour' },
    { key: 'kat', label: 'Kat' },
    { key: 'homeDeliveryCharge', label: 'Home Delivery' },
    { key: 'crossingFreight', label: 'Crossing Freight' },
    { key: 'cartageDalaliPf', label: 'Cartage / Dalali / PF' },
    { key: 'gstAmount', label: 'GST Amount' },
    { key: 'cashPayment', label: 'Cash Payment' },
    { key: 'cashReceived', label: 'Cash Received' },
    { key: 'remark', label: 'Remark' },
    { key: 'toPay', label: 'To Pay Freight' },
    { key: 'netTotal', label: 'Challan TOTAL' },
];

const CHALLAN_TOTAL_LABELS = new Set(['To Pay Freight', 'Challan TOTAL']);

function biltyChanges(
    originalIds: string[],
    currentIds: string[],
    rows: Eligible[],
): ChangeReview[] {
    const describe = (id: string) => {
        const row = rows.find((candidate) => candidate.id === id);

        return row
            ? `${row.lr_number ?? '—'} · ${formatWeightKg(row.weight_kg)} · ${formatAmount(row.freight_total)}`
            : id;
    };
    const added = currentIds
        .filter((id) => !originalIds.includes(id))
        .map((id): ChangeReview => ({
            label: 'Bilty',
            previous: '—',
            next: describe(id),
            changeType: 'added',
            group: 'Loaded Bilties',
        }));
    const removed = originalIds
        .filter((id) => !currentIds.includes(id))
        .map((id): ChangeReview => ({
            label: 'Bilty',
            previous: describe(id),
            next: '—',
            changeType: 'removed',
            group: 'Loaded Bilties',
        }));

    return [...added, ...removed];
}

export default function PartloadChallanForm({
    mode,
    challan,
    selectedBiltyIds,
    eligibleBilties,
    stationOptions: initialStations,
    vehicleOptions,
    driverOptions,
    toAccountPartyOptions = [],
    deliveryAtPartyOptions = [],
    permissions,
    filters,
    urls,
}: PartloadChallanFormProps) {
    const restored = useRestoredCreateFormDraft<PartloadChallanCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.partloadChallans,
        `${filters?.from_station_id ?? ''}:${filters?.to_station_id ?? ''}`,
    );
    const [lines, setLines] = useState<DetailLine[]>(() =>
        mergeCreateFormDraft(
            linesFromBiltyIds(selectedBiltyIds ?? []),
            restored?.lines,
        ),
    );
    const [addForStationId, setAddForStationId] = useState('');
    const [addForMessage, setAddForMessage] = useState<string | null>(null);
    const [stations, setStations] = useState(initialStations);
    const [challanDate, setChallanDate] = useState(
        restored?.challanDate ??
            challan?.challan_date ??
            new Date().toISOString().slice(0, 10),
    );
    const [fromStationId, setFromStationId] = useState(
        restored?.fromStationId ??
            challan?.from_station_id ??
            filters?.from_station_id ??
            '',
    );
    const [toStationId, setToStationId] = useState(
        restored?.toStationId ??
            challan?.to_station_id ??
            filters?.to_station_id ??
            '',
    );
    const [vehicleId, setVehicleId] = useState(
        restored?.vehicleId ?? challan?.vehicle_id ?? '',
    );
    const [driverPartyId, setDriverPartyId] = useState(
        restored?.driverPartyId ?? challan?.driver_party_id ?? '',
    );
    const [toAccountPartyId, setToAccountPartyId] = useState(
        restored?.toAccountPartyId ?? challan?.to_account_party_id ?? '',
    );
    const [deliveryAtPartyId, setDeliveryAtPartyId] = useState(
        restored?.deliveryAtPartyId ?? challan?.delivery_at_party_id ?? '',
    );

    const [truckFreight, setTruckFreight] = useState(
        restored?.truckFreight ?? challan?.truck_freight ?? '0',
    );
    const [labourCharge, setLabourCharge] = useState(
        restored?.labourCharge ?? challan?.labour_charge ?? '0',
    );
    const [kat, setKat] = useState(restored?.kat ?? challan?.kat ?? '0');
    const [homeDeliveryCharge, setHomeDeliveryCharge] = useState(
        restored?.homeDeliveryCharge ?? challan?.home_delivery_charge ?? '0',
    );
    const [crossingFreight, setCrossingFreight] = useState(
        restored?.crossingFreight ?? challan?.crossing_freight ?? '0',
    );
    const [cartageDalaliPf, setCartageDalaliPf] = useState(
        restored?.cartageDalaliPf ?? challan?.cartage_dalali_pf ?? '0',
    );
    const [gstAmount, setGstAmount] = useState(
        restored?.gstAmount ?? challan?.gst_amount ?? '0',
    );
    const [cashReceived, setCashReceived] = useState(
        restored?.cashReceived ?? challan?.cash_received ?? '0',
    );
    const [cashPayment, setCashPayment] = useState(
        restored?.cashPayment ?? challan?.cash_payment ?? '0',
    );
    const [remark, setRemark] = useState(
        restored?.remark ?? challan?.remark ?? '',
    );
    const [vehicleLabel, setVehicleLabel] = useState('');
    const [driverLabel, setDriverLabel] = useState('');
    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.partloadChallans,
        contextId: `${filters?.from_station_id ?? ''}:${filters?.to_station_id ?? ''}`,
        formId: FORM_ID,
        watch: {
            lines,
            challanDate,
            fromStationId,
            toStationId,
            vehicleId,
            driverPartyId,
            toAccountPartyId,
            deliveryAtPartyId,
            truckFreight,
            labourCharge,
            kat,
            homeDeliveryCharge,
            crossingFreight,
            cartageDalaliPf,
            gstAmount,
            cashReceived,
            cashPayment,
            remark,
        },
        getSnapshot: () =>
            ({
                lines,
                challanDate,
                fromStationId,
                toStationId,
                vehicleId,
                driverPartyId,
                toAccountPartyId,
                deliveryAtPartyId,
                truckFreight,
                labourCharge,
                kat,
                homeDeliveryCharge,
                crossingFreight,
                cartageDalaliPf,
                gstAmount,
                cashReceived,
                cashPayment,
                remark,
            }) satisfies PartloadChallanCreateDraft,
    });
    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<PartloadChallanFormReview | null>(
        null,
    );
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [addLineConfirmOpen, setAddLineConfirmOpen] = useState(false);
    // Legacy: saving a Challan places selected Bilties In Transit and persists Created.
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const skipAddLinePromptRef = useRef(false);

    const canQuickCreateStations =
        permissions?.can_quick_create_stations === true &&
        Boolean(urls.stations_store);
    const canCreateMasters = permissions?.can_create_masters === true;

    const poolRows: PoolRow[] = useMemo(
        () =>
            eligibleBilties.map((row) => ({
                ...row,
                optionKey: poolOptionKey(row),
            })),
        [eligibleBilties],
    );

    const poolByKey = useMemo(() => {
        const map = new Map<string, PoolRow>();

        for (const row of poolRows) {
            map.set(row.optionKey, row);
        }

        return map;
    }, [poolRows]);

    const usedOptionKeys = useMemo(() => {
        const keys = new Set<string>();

        for (const line of lines) {
            if (line.optionKey !== '') {
                keys.add(line.optionKey);
            }
        }

        return keys;
    }, [lines]);

    const filledLines = useMemo(
        () => lines.filter((line) => line.optionKey !== ''),
        [lines],
    );

    const selectedIds = useMemo(
        () => filledLines.map((line) => line.optionKey),
        [filledLines],
    );

    const selectedRows = useMemo(
        () =>
            selectedIds
                .map((id) => poolByKey.get(id))
                .filter((row): row is PoolRow => row !== undefined),
        [poolByKey, selectedIds],
    );

    const destinationStations = useMemo(() => {
        const ids = new Set<string>();

        for (const row of poolRows) {
            if (row.to_station_id) {
                ids.add(row.to_station_id);
            }
        }

        return stations
            .filter((station) => ids.has(station.id))
            .sort((a, b) => (a.name ?? '').localeCompare(b.name ?? ''));
    }, [poolRows, stations]);

    const unusedPoolRows = useMemo(
        () => poolRows.filter((row) => !usedOptionKeys.has(row.optionKey)),
        [poolRows, usedOptionKeys],
    );

    const optionsForLine = useCallback(
        (currentKey: string): ComboboxOption[] =>
            poolRows
                .filter(
                    (row) =>
                        row.optionKey === currentKey ||
                        !usedOptionKeys.has(row.optionKey),
                )
                .map((row) => ({
                    id: row.optionKey,
                    label: row.lr_number ?? '—',
                    description: `${lineTypeLabel(row)} · ${consigneeDisplay(row)}`,
                })),
        [poolRows, usedOptionKeys],
    );

    const crossingFreightFromLines = useMemo(() => {
        let sum = 0;

        for (const line of filledLines) {
            const row = poolByKey.get(line.optionKey);

            if (row?.is_transshipment) {
                sum += numVal(row.freight_total);
            }
        }

        return sum;
    }, [filledLines, poolByKey]);

    useEffect(() => {
        const formatted =
            crossingFreightFromLines === 0
                ? '0'
                : crossingFreightFromLines.toFixed(2);
        setCrossingFreight(formatted);
    }, [crossingFreightFromLines]);

    const cartageGstFromBookingLines = useMemo(() => {
        let cartage = 0;
        let gst = 0;

        for (const line of filledLines) {
            const row = poolByKey.get(line.optionKey);

            if (row === undefined || row.is_transshipment) {
                continue;
            }

            cartage += numVal(row.cartage_amount);
            gst += numVal(row.gst_amount);
        }

        return { cartage, gst };
    }, [filledLines, poolByKey]);

    useEffect(() => {
        const { cartage, gst } = cartageGstFromBookingLines;
        setCartageDalaliPf(cartage === 0 ? '0' : cartage.toFixed(2));
        setGstAmount(gst === 0 ? '0' : gst.toFixed(2));
    }, [cartageGstFromBookingLines]);

    const totalsPreview = useMemo(() => {
        let toPay = 0;
        let paid = 0;
        for (const row of selectedRows) {
            const amt = numVal(row.freight_total);
            if (row.freight_payment_term === 'to_pay') {
                toPay += amt;
            } else if (
                row.freight_payment_term === 'paid' ||
                row.freight_payment_term === 'tbb'
            ) {
                // Legacy Paid Amt / Adv. Rec. includes Paid and TBB.
                paid += amt;
            }
        }
        const netTotal =
            toPay +
            numVal(crossingFreight) -
            numVal(labourCharge) -
            numVal(kat) -
            numVal(homeDeliveryCharge) -
            numVal(truckFreight) +
            numVal(cashPayment) -
            numVal(cashReceived);

        return { toPay, paid, netTotal };
    }, [
        cashPayment,
        cashReceived,
        crossingFreight,
        homeDeliveryCharge,
        kat,
        labourCharge,
        selectedRows,
        truckFreight,
    ]);

    const stationName = (id: string) =>
        stations.find((station) => station.id === id)?.name ?? '';
    const vehicleName = () =>
        vehicleLabel ||
        (vehicleOptions.find((vehicle) => vehicle.id === vehicleId)
            ?.registration_number ??
            '');
    const driverName = () =>
        driverLabel ||
        (driverOptions.find((driver) => driver.id === driverPartyId)?.name ??
            '');
    const toAccountName = () =>
        toAccountPartyOptions.find((party) => party.id === toAccountPartyId)
            ?.name ?? '';
    const deliveryAtName = () =>
        deliveryAtPartyOptions.find((party) => party.id === deliveryAtPartyId)
            ?.name ?? '';

    const comparableValues = (): Record<string, string> => ({
        challanDate: formatDisplayDate(challanDate),
        fromStation: stationName(fromStationId),
        toStation: stationName(toStationId),
        vehicle: vehicleName(),
        driver: driverName(),
        toAccount: toAccountName(),
        deliveryAt: deliveryAtName(),
        truckFreight: formatAmount(truckFreight || 0),
        labourCharge: formatAmount(labourCharge || 0),
        kat: formatAmount(kat || 0),
        homeDeliveryCharge: formatAmount(homeDeliveryCharge || 0),
        crossingFreight: formatAmount(crossingFreight || 0),
        cartageDalaliPf: formatAmount(cartageDalaliPf || 0),
        gstAmount: formatAmount(gstAmount || 0),
        cashPayment: formatAmount(cashPayment || 0),
        cashReceived: formatAmount(cashReceived || 0),
        remark: remark.trim(),
        toPay: formatAmount(totalsPreview.toPay),
        netTotal: formatAmount(totalsPreview.netTotal),
    });
    const [originalComparable] = useState(comparableValues);
    const [originalSelected] = useState(selectedBiltyIds ?? []);

    const buildReview = (dispatch: boolean): PartloadChallanFormReview => ({
        mode,
        dispatch,
        challanNumber:
            mode === 'edit'
                ? (challan?.challan_number ?? '')
                : 'Auto-generated on save',
        challanDate,
        from: stationName(fromStationId),
        to: stationName(toStationId),
        vehicle: vehicleName(),
        driver: driverName(),
        remark: remark.trim(),
        bilties: selectedRows.map((row) => ({
            id: row.id,
            biltyNumber: row.lr_number ?? '—',
            customer: row.billing_customer_name,
            to: row.to_station_name,
            packages: row.packages,
            weightKg: row.weight_kg,
            freight: row.freight_total,
            term: row.freight_payment_term,
        })),
        settlement: {
            toPay: totalsPreview.toPay,
            paid: totalsPreview.paid,
            crossingFreight: numVal(crossingFreight),
            truckFreight: numVal(truckFreight),
            labourCharge: numVal(labourCharge),
            kat: numVal(kat),
            homeDeliveryCharge: numVal(homeDeliveryCharge),
            otherCharge: null,
            cashPaid: numVal(cashPayment),
            cashReceived: numVal(cashReceived),
            cartageDalaliPf: numVal(cartageDalaliPf),
            gstAmount: numVal(gstAmount),
            netTotal: totalsPreview.netTotal,
            settlementParty: toAccountName() || null,
            deliveryAt: deliveryAtName() || null,
        },
        changes:
            mode === 'edit'
                ? [
                      ...diffScalarFields(
                          originalComparable,
                          comparableValues(),
                          CHALLAN_COMPARISON_FIELDS,
                      ).map((change) =>
                          CHALLAN_TOTAL_LABELS.has(change.label)
                              ? { ...change, bold: true }
                              : change,
                      ),
                      ...biltyChanges(
                          originalSelected,
                          selectedIds,
                          eligibleBilties,
                      ),
                  ]
                : [],
    });

    const openReview = () => {
        const formElement = document.getElementById(
            FORM_ID,
        ) as HTMLFormElement | null;
        if (formElement && !formElement.reportValidity()) {
            return;
        }
        setConfirmErrors([]);
        setReview(buildReview(false));
        setConfirmOpen(true);
    };

    const reloadEligible = (fromId: string, toId: string) => {
        if (mode !== 'create') {
            return;
        }
        setLines([emptyLine()]);
        router.get(
            urls.create ?? '/partload/challans/create',
            {
                from_station_id: fromId || undefined,
                to_station_id: toId || undefined,
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ['eligibleBilties'],
            },
        );
    };

    const rememberStation = (option: StationSelectOption | null) => {
        if (!option) {
            return;
        }
        setStations((current) =>
            current.some((row) => row.id === option.id)
                ? current
                : [
                      ...current,
                      {
                          id: option.id,
                          name: option.name ?? null,
                          city: option.city ?? null,
                          state: option.state ?? null,
                      },
                  ],
        );
    };

    const setLineOptionKey = (lineId: string, optionKey: string) => {
        setLines((current) =>
            current.map((line) =>
                line.lineId === lineId ? { ...line, optionKey } : line,
            ),
        );

        if (optionKey === '' || skipAddLinePromptRef.current) {
            return;
        }

        const remainingUnused = poolRows.some(
            (row) =>
                row.optionKey !== optionKey &&
                !usedOptionKeys.has(row.optionKey) &&
                !lines.some(
                    (line) =>
                        line.lineId !== lineId &&
                        line.optionKey === row.optionKey,
                ),
        );

        if (remainingUnused) {
            setAddLineConfirmOpen(true);
        }
    };

    const addEmptyLine = () => {
        setLines((current) => [...current, emptyLine()]);
    };

    const removeLine = (lineId: string) => {
        setLines((current) => {
            const next = current.filter((line) => line.lineId !== lineId);

            return next.length === 0 ? [emptyLine()] : next;
        });
    };

    const appendLinesForKeys = (keys: string[]) => {
        skipAddLinePromptRef.current = true;
        setLines((current) => {
            const used = new Set(
                current
                    .map((line) => line.optionKey)
                    .filter((key) => key !== ''),
            );
            const appended = keys
                .filter((key) => !used.has(key))
                .map((optionKey) => ({
                    lineId: newLineId(),
                    optionKey,
                }));

            if (appended.length === 0) {
                return current;
            }

            const filled = current.filter((line) => line.optionKey !== '');

            return [...filled, ...appended, emptyLine()];
        });
        queueMicrotask(() => {
            skipAddLinePromptRef.current = false;
        });
    };

    const handleAddFor = (stationId: string) => {
        setAddForStationId(stationId);

        if (stationId === '') {
            setAddForMessage(null);

            return;
        }

        const matching =
            stationId === ADD_FOR_ALL
                ? unusedPoolRows
                : unusedPoolRows.filter(
                      (row) => row.to_station_id === stationId,
                  );

        if (matching.length === 0) {
            setAddForMessage(
                stationId === ADD_FOR_ALL
                    ? 'No eligible booking or crossing lines remain to add.'
                    : 'No eligible lines found for this destination station.',
            );
            setAddForStationId('');

            return;
        }

        const addedCount = matching.length;
        appendLinesForKeys(matching.map((row) => row.optionKey));

        setAddForMessage(
            `Added ${addedCount} line${addedCount === 1 ? '' : 's'}.`,
        );
        setAddForStationId('');
    };

    const loadingSummary = useMemo(() => {
        let packages = 0;
        let weight = 0;
        for (const row of selectedRows) {
            packages += numVal(row.packages);
            weight += numVal(row.weight_kg);
        }

        return { packages, weight };
    }, [selectedRows]);

    const title =
        mode === 'create'
            ? 'Create Challan'
            : `Edit Challan ${challan?.challan_number ?? ''}`;

    return (
        <>
            <Head title={title} />
            <AppIndexPage>
                <AppIndexListCard
                    title={title}
                    toolbar={
                        <div className="flex gap-2">
                            {mode === 'edit' && urls.show ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.show}>View Challan</Link>
                                </Button>
                            ) : null}
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.index}>Back</Link>
                            </Button>
                        </div>
                    }
                >
                    <Form
                        ref={formRef}
                        id={FORM_ID}
                        action={mode === 'create' ? urls.store! : urls.update!}
                        method={mode === 'create' ? 'post' : 'patch'}
                        className="space-y-4 p-4 sm:space-y-5"
                        options={{ preserveScroll: true }}
                        onBefore={() => {
                            if (submitAllowed.current) {
                                return true;
                            }
                            openReview();

                            return false;
                        }}
                        onStart={() => setSubmitting(true)}
                        onFinish={() => {
                            submitAllowed.current = false;
                            setSubmitting(false);
                        }}
                        onSuccess={() => {
                            draft.markSubmittedSuccessfully();
                            setConfirmOpen(false);
                        }}
                        onError={(errors) =>
                            setConfirmErrors([
                                ...new Set(Object.values(errors)),
                            ])
                        }
                    >
                        {({ errors, processing }) => (
                            <>
                                <PartloadBiltyFormSection
                                    step={1}
                                    title="Route & Vehicle"
                                    accent="booking"
                                    headRight={
                                        <div className="space-y-1">
                                            <Label htmlFor="challan_date">
                                                Challan Date
                                            </Label>
                                            <Input
                                                id="challan_date"
                                                name="challan_date"
                                                type="date"
                                                className="h-9 w-40"
                                                value={challanDate}
                                                onChange={(e) =>
                                                    setChallanDate(
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </div>
                                    }
                                >
                                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                                        <div className="space-y-1">
                                            <Label>Challan Number</Label>
                                            <Input
                                                readOnly
                                                className="h-9 bg-muted/40"
                                                value={
                                                    mode === 'edit'
                                                        ? (challan?.challan_number ??
                                                          '')
                                                        : 'Auto'
                                                }
                                            />
                                        </div>
                                        <SearchableStationSelect
                                            id="from_station_id"
                                            name="from_station_id"
                                            label="From Station"
                                            options={stations}
                                            value={fromStationId}
                                            onValueChange={(next, option) => {
                                                rememberStation(option);
                                                setFromStationId(next);
                                                reloadEligible(
                                                    next,
                                                    toStationId,
                                                );
                                            }}
                                            required
                                            createStoreUrl={
                                                canQuickCreateStations
                                                    ? urls.stations_store
                                                    : undefined
                                            }
                                            error={errors.from_station_id}
                                        />
                                        <SearchableStationSelect
                                            id="to_station_id"
                                            name="to_station_id"
                                            label="To Station"
                                            options={stations}
                                            value={toStationId}
                                            onValueChange={(next, option) => {
                                                rememberStation(option);
                                                setToStationId(next);
                                                reloadEligible(
                                                    fromStationId,
                                                    next,
                                                );
                                            }}
                                            required
                                            createStoreUrl={
                                                canQuickCreateStations
                                                    ? urls.stations_store
                                                    : undefined
                                            }
                                            error={errors.to_station_id}
                                        />
                                        <SearchableVehicleSelect
                                            id="vehicle_id"
                                            name="vehicle_id"
                                            label="Truck"
                                            options={vehicleOptions}
                                            searchUrl={urls.vehicles_options}
                                            value={vehicleId}
                                            onValueChange={(next, option) => {
                                                setVehicleId(next);
                                                setVehicleLabel(
                                                    option?.registration_number ??
                                                        '',
                                                );
                                                if (
                                                    option?.primary_driver_party_id &&
                                                    driverPartyId === ''
                                                ) {
                                                    setDriverPartyId(
                                                        option.primary_driver_party_id,
                                                    );
                                                    setDriverLabel(
                                                        option.primary_driver_name ??
                                                            '',
                                                    );
                                                }
                                            }}
                                            required
                                            createStoreUrl={
                                                canCreateMasters
                                                    ? urls.vehicles_store
                                                    : undefined
                                            }
                                            partiesOptionsUrl={
                                                urls.parties_options
                                            }
                                            partiesStoreUrl={
                                                canCreateMasters
                                                    ? urls.parties_store
                                                    : undefined
                                            }
                                            allowOwnQuickCreate={
                                                canCreateMasters &&
                                                (permissions?.allowed_vehicle_ownerships?.includes(
                                                    'own',
                                                ) ??
                                                    false)
                                            }
                                            allowMarketQuickCreate={
                                                canCreateMasters &&
                                                (permissions?.allowed_vehicle_ownerships?.includes(
                                                    'market',
                                                ) ??
                                                    true)
                                            }
                                            emptyMessage="No vehicles in this branch."
                                            error={errors.vehicle_id}
                                        />
                                        <SearchablePartySelect
                                            id="driver_party_id"
                                            name="driver_party_id"
                                            label="Driver"
                                            options={driverOptions}
                                            searchUrl={urls.parties_options}
                                            role="driver"
                                            value={driverPartyId}
                                            onValueChange={setDriverPartyId}
                                            onPartyChange={(party) =>
                                                setDriverLabel(
                                                    party?.name ?? '',
                                                )
                                            }
                                            required
                                            createStoreUrl={
                                                canCreateMasters
                                                    ? urls.parties_store
                                                    : undefined
                                            }
                                            createRole="driver"
                                            emptyMessage="No drivers found."
                                            error={errors.driver_party_id}
                                        />
                                    </div>
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormSection
                                    step={2}
                                    title="Loaded Items"
                                    accent="parties"
                                    headRight={
                                        <div className="min-w-[14rem] space-y-1">
                                            <SearchableStationSelect
                                                id="add_for_station_id"
                                                name="add_for_station_id"
                                                label="Add For"
                                                options={[
                                                    {
                                                        id: ADD_FOR_ALL,
                                                        name: 'ALL',
                                                    },
                                                    ...destinationStations,
                                                ]}
                                                value={addForStationId}
                                                onValueChange={handleAddFor}
                                                disabled={poolRows.length === 0}
                                                placeholder="Search and select destination station..."
                                            />
                                            {addForMessage ? (
                                                <p className="text-xs text-muted-foreground">
                                                    {addForMessage}
                                                </p>
                                            ) : (
                                                <p className="text-xs text-muted-foreground">
                                                    Bulk-add unused lines by
                                                    destination, or pick each GR
                                                    below.
                                                </p>
                                            )}
                                        </div>
                                    }
                                >
                                    {errors.lorry_receipt_ids ? (
                                        <p className="text-sm text-destructive">
                                            {errors.lorry_receipt_ids}
                                        </p>
                                    ) : null}
                                    {errors.partload_inward_line_ids ? (
                                        <p className="text-sm text-destructive">
                                            {errors.partload_inward_line_ids}
                                        </p>
                                    ) : null}
                                    <div className="-mx-3 -mb-3 overflow-x-auto border-t sm:-mx-4">
                                        <table className="w-full min-w-[1040px] text-left text-sm">
                                            <thead className="border-b bg-muted/40 text-muted-foreground">
                                                <tr>
                                                    <th className="w-12 px-3 py-2 font-medium">
                                                        Sr.
                                                    </th>
                                                    <th className="min-w-[10rem] px-3 py-2 font-medium">
                                                        GR / Bilty No.
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Type
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Consignee
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Station (To)
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Goods
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Packages
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Weight (KG)
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Freight
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        B.O.B.
                                                    </th>
                                                    <th className="w-20 px-3 py-2 font-medium">
                                                        Remove
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {lines.map((line, index) => {
                                                    const row = line.optionKey
                                                        ? poolByKey.get(
                                                              line.optionKey,
                                                          )
                                                        : undefined;
                                                    const locked =
                                                        row !== undefined;

                                                    return (
                                                        <tr
                                                            key={line.lineId}
                                                            className="border-b last:border-0"
                                                        >
                                                            <td className="px-3 py-2 text-muted-foreground tabular-nums">
                                                                {index + 1}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {locked ? (
                                                                    <>
                                                                        <span className="font-medium">
                                                                            {
                                                                                row.lr_number
                                                                            }
                                                                        </span>
                                                                        {isInwardRow(
                                                                            row,
                                                                        ) ? (
                                                                            <input
                                                                                type="hidden"
                                                                                name="partload_inward_line_ids[]"
                                                                                value={
                                                                                    row.partload_inward_line_id ??
                                                                                    row.id.replace(
                                                                                        /^inward:/,
                                                                                        '',
                                                                                    )
                                                                                }
                                                                            />
                                                                        ) : (
                                                                            <input
                                                                                type="hidden"
                                                                                name="lorry_receipt_ids[]"
                                                                                value={
                                                                                    row.id
                                                                                }
                                                                            />
                                                                        )}
                                                                    </>
                                                                ) : (
                                                                    <SearchableCombobox
                                                                        id={`gr_${line.lineId}`}
                                                                        name={`gr_${line.lineId}`}
                                                                        label="GR / Bilty"
                                                                        className="[&_label]:sr-only"
                                                                        options={optionsForLine(
                                                                            line.optionKey,
                                                                        )}
                                                                        value={
                                                                            line.optionKey
                                                                        }
                                                                        onValueChange={(
                                                                            key,
                                                                        ) => {
                                                                            if (
                                                                                key
                                                                            ) {
                                                                                setLineOptionKey(
                                                                                    line.lineId,
                                                                                    key,
                                                                                );
                                                                            }
                                                                        }}
                                                                        placeholder="Search GR…"
                                                                        emptyMessage="No eligible GR available."
                                                                    />
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row
                                                                    ? lineTypeLabel(
                                                                          row,
                                                                      )
                                                                    : '—'}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row
                                                                    ? consigneeDisplay(
                                                                          row,
                                                                      )
                                                                    : '—'}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row?.to_station_name ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row?.goods_name ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row
                                                                    ? formatQuantity(
                                                                          row.packages,
                                                                      )
                                                                    : '—'}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row
                                                                    ? formatQuantity(
                                                                          row.weight_kg,
                                                                      )
                                                                    : '—'}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row
                                                                    ? formatAmount(
                                                                          row.freight_total,
                                                                      )
                                                                    : '—'}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row
                                                                    ? (row.freight_payment_term_label ??
                                                                      freightTermLabel(
                                                                          row.freight_payment_term,
                                                                      ))
                                                                    : '—'}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="sm"
                                                                    onClick={() =>
                                                                        removeLine(
                                                                            line.lineId,
                                                                        )
                                                                    }
                                                                >
                                                                    Remove
                                                                </Button>
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                                {poolRows.length === 0 ? (
                                                    <tr>
                                                        <td
                                                            colSpan={10}
                                                            className="px-3 py-6 text-center text-muted-foreground"
                                                        >
                                                            No eligible booking
                                                            or crossing lines
                                                            for this route.
                                                        </td>
                                                    </tr>
                                                ) : null}
                                            </tbody>
                                        </table>
                                    </div>
                                    <div className="flex flex-wrap items-center justify-end gap-2 pt-2">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                handleAddFor(ADD_FOR_ALL)
                                            }
                                            disabled={
                                                unusedPoolRows.length === 0
                                            }
                                        >
                                            Select All
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => {
                                                skipAddLinePromptRef.current = true;
                                                setLines([emptyLine()]);
                                                queueMicrotask(() => {
                                                    skipAddLinePromptRef.current = false;
                                                });
                                            }}
                                            disabled={
                                                lines.filter(
                                                    (line) =>
                                                        line.optionKey !== '',
                                                ).length === 0
                                            }
                                        >
                                            Clear
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={addEmptyLine}
                                            disabled={poolRows.length === 0}
                                        >
                                            Add Line
                                        </Button>
                                    </div>
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormSection
                                    step={3}
                                    title="Charges & Total"
                                    accent="charges"
                                >
                                    <input
                                        type="hidden"
                                        name="crossing_freight"
                                        value={crossingFreight}
                                    />
                                    <input
                                        type="hidden"
                                        name="cartage_dalali_pf"
                                        value={cartageDalaliPf}
                                    />
                                    <input
                                        type="hidden"
                                        name="gst_amount"
                                        value={gstAmount}
                                    />
                                    <div className="grid gap-4 lg:grid-cols-2">
                                        <dl className="space-y-2 rounded-md border bg-muted/15 p-3 text-sm">
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Total Weight (KG)
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatQuantity(
                                                        String(
                                                            loadingSummary.weight,
                                                        ),
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Total Nugs (packages)
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatQuantity(
                                                        String(
                                                            loadingSummary.packages,
                                                        ),
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    To Pay Amount
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatAmount(
                                                        totalsPreview.toPay,
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Paid Amt / Adv. Rec.
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatAmount(
                                                        totalsPreview.paid,
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Crossing Freight
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatAmount(
                                                        crossingFreight,
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Cartage / Dalali / PF
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatAmount(
                                                        cartageDalaliPf,
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    GST Tax
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatAmount(gstAmount)}
                                                </dd>
                                            </div>
                                        </dl>
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-1">
                                                <Label htmlFor="labour_charge">
                                                    Labour Commission
                                                </Label>
                                                <NumericInput
                                                    id="labour_charge"
                                                    name="labour_charge"
                                                    decimals={2}
                                                    value={labourCharge}
                                                    onChange={setLabourCharge}
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="kat">Kat</Label>
                                                <NumericInput
                                                    id="kat"
                                                    name="kat"
                                                    decimals={2}
                                                    value={kat}
                                                    onChange={setKat}
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="home_delivery_charge">
                                                    Home Delivery
                                                </Label>
                                                <NumericInput
                                                    id="home_delivery_charge"
                                                    name="home_delivery_charge"
                                                    decimals={2}
                                                    value={homeDeliveryCharge}
                                                    onChange={
                                                        setHomeDeliveryCharge
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="truck_freight">
                                                    Truck Freight
                                                </Label>
                                                <NumericInput
                                                    id="truck_freight"
                                                    name="truck_freight"
                                                    decimals={2}
                                                    value={truckFreight}
                                                    onChange={setTruckFreight}
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="cash_received">
                                                    Cash Receive
                                                </Label>
                                                <NumericInput
                                                    id="cash_received"
                                                    name="cash_received"
                                                    decimals={2}
                                                    value={cashReceived}
                                                    onChange={setCashReceived}
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="cash_payment">
                                                    Cash Paid
                                                </Label>
                                                <NumericInput
                                                    id="cash_payment"
                                                    name="cash_payment"
                                                    decimals={2}
                                                    value={cashPayment}
                                                    onChange={setCashPayment}
                                                />
                                            </div>
                                            <div className="flex justify-between gap-2 border-t pt-2 sm:col-span-2">
                                                <span className="font-semibold">
                                                    TOTAL
                                                </span>
                                                <span className="text-base font-bold text-[#2FB36F] tabular-nums">
                                                    {formatAmount(
                                                        totalsPreview.netTotal,
                                                    )}
                                                </span>
                                            </div>
                                            <div className="space-y-1 sm:col-span-2">
                                                <SearchablePartySelect
                                                    id="to_account_party_id"
                                                    name="to_account_party_id"
                                                    label="To (Account)"
                                                    options={
                                                        toAccountPartyOptions
                                                    }
                                                    value={toAccountPartyId}
                                                    onValueChange={
                                                        setToAccountPartyId
                                                    }
                                                    emptyMessage="No settlement accounts."
                                                    error={
                                                        errors.to_account_party_id
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1 sm:col-span-2">
                                                <SearchablePartySelect
                                                    id="delivery_at_party_id"
                                                    name="delivery_at_party_id"
                                                    label="Delivery At"
                                                    options={
                                                        deliveryAtPartyOptions
                                                    }
                                                    value={deliveryAtPartyId}
                                                    onValueChange={
                                                        setDeliveryAtPartyId
                                                    }
                                                    emptyMessage="No Delivery At parties."
                                                    error={
                                                        errors.delivery_at_party_id
                                                    }
                                                />
                                            </div>
                                        </div>
                                    </div>
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormSection
                                    step={4}
                                    title="Remark"
                                    accent="shipment"
                                >
                                    <Input
                                        id="remark"
                                        name="remark"
                                        value={remark}
                                        onChange={(e) =>
                                            setRemark(e.target.value)
                                        }
                                        placeholder="Optional remark"
                                    />
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormActions>
                                    <CreateFormDraftClearButton
                                        enabled={mode === 'create'}
                                        disabled={processing}
                                        onClear={draft.clearDraftAndReload}
                                    />
                                    <Button
                                        type="button"
                                        disabled={
                                            processing ||
                                            filledLines.length === 0
                                        }
                                        onClick={() => openReview()}
                                    >
                                        {mode === 'create'
                                            ? 'Review & Save Challan'
                                            : 'Review & Update Challan'}
                                    </Button>
                                </PartloadBiltyFormActions>
                            </>
                        )}
                    </Form>
                </AppIndexListCard>
            </AppIndexPage>

            <PartloadChallanConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                review={review}
                processing={submitting}
                errors={confirmErrors}
                onConfirm={() => {
                    submitAllowed.current = true;
                    setConfirmErrors([]);
                    formRef.current?.submit();
                }}
            />

            <ConfirmationDialog
                open={addLineConfirmOpen}
                onOpenChange={setAddLineConfirmOpen}
                tone="create"
                size="compact"
                title="Add another line?"
                description="Do you want to add another GR / Bilty line?"
                confirmLabel="Add Line"
                dismissLabel="No"
                onConfirm={() => {
                    setAddLineConfirmOpen(false);
                    addEmptyLine();
                }}
            />
        </>
    );
}
