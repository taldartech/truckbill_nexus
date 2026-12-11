import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, Link, router } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    PartloadChallanConfirmationDialog,
    type PartloadChallanFormReview,
} from '@/components/partload/partload-challan-dialogs';
import { freightTermLabel } from '@/components/partload/partload-freight-term';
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
    formatKgAsMt,
    formatQuantity,
} from '@/lib/display-format';

const LOAD_FILTER_ALL = '__all__';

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
};

export type ChallanDetailForEdit = {
    id: string;
    challan_number: string;
    challan_date: string | null;
    from_station_id: string | null;
    to_station_id: string | null;
    vehicle_id: string | null;
    driver_party_id: string | null;
    to_account_party_id: string | null;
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

const CHALLAN_COMPARISON_FIELDS: { key: string; label: string }[] = [
    { key: 'challanDate', label: 'Challan Date' },
    { key: 'fromStation', label: 'From Station' },
    { key: 'toStation', label: 'To Station' },
    { key: 'vehicle', label: 'Vehicle' },
    { key: 'driver', label: 'Driver' },
    { key: 'toAccount', label: 'To Account (Settlement)' },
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
            ? `${row.lr_number ?? '—'} · ${formatKgAsMt(row.weight_kg)} · ${formatAmount(row.freight_total)}`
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
    permissions,
    filters,
    urls,
}: PartloadChallanFormProps) {
    const [selected, setSelected] = useState<string[]>(selectedBiltyIds ?? []);
    const [stations, setStations] = useState(initialStations);
    const [challanDate, setChallanDate] = useState(
        challan?.challan_date ?? new Date().toISOString().slice(0, 10),
    );
    const [fromStationId, setFromStationId] = useState(
        challan?.from_station_id ?? filters?.from_station_id ?? '',
    );
    const [toStationId, setToStationId] = useState(
        challan?.to_station_id ?? filters?.to_station_id ?? '',
    );
    const [vehicleId, setVehicleId] = useState(challan?.vehicle_id ?? '');
    const [driverPartyId, setDriverPartyId] = useState(
        challan?.driver_party_id ?? '',
    );
    const [toAccountPartyId, setToAccountPartyId] = useState(
        challan?.to_account_party_id ?? '',
    );

    const [truckFreight, setTruckFreight] = useState(
        challan?.truck_freight ?? '0',
    );
    const [labourCharge, setLabourCharge] = useState(
        challan?.labour_charge ?? '0',
    );
    const [kat, setKat] = useState(challan?.kat ?? '0');
    const [homeDeliveryCharge, setHomeDeliveryCharge] = useState(
        challan?.home_delivery_charge ?? '0',
    );
    const [crossingFreight, setCrossingFreight] = useState(
        challan?.crossing_freight ?? '0',
    );
    const [cartageDalaliPf, setCartageDalaliPf] = useState(
        challan?.cartage_dalali_pf ?? '0',
    );
    const [gstAmount, setGstAmount] = useState(challan?.gst_amount ?? '0');
    const [cashReceived, setCashReceived] = useState(
        challan?.cash_received ?? '0',
    );
    const [cashPayment, setCashPayment] = useState(
        challan?.cash_payment ?? '0',
    );
    const [remark, setRemark] = useState(challan?.remark ?? '');
    const [vehicleLabel, setVehicleLabel] = useState('');
    const [driverLabel, setDriverLabel] = useState('');
    const [loadFilterToStationId, setLoadFilterToStationId] =
        useState(LOAD_FILTER_ALL);

    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<PartloadChallanFormReview | null>(
        null,
    );
    const [confirmOpen, setConfirmOpen] = useState(false);
    // Legacy: saving a Challan places selected Bilties In Transit (Nexus: Dispatched).
    const [dispatchOnSave, setDispatchOnSave] = useState(true);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const canQuickCreateStations =
        permissions?.can_quick_create_stations === true &&
        Boolean(urls.stations_store);
    const canCreateMasters = permissions?.can_create_masters === true;

    const selectedRows = useMemo(
        () => eligibleBilties.filter((row) => selected.includes(row.id)),
        [eligibleBilties, selected],
    );

    const totalsPreview = useMemo(() => {
        let toPay = 0;
        let paid = 0;
        for (const row of selectedRows) {
            const amt = numVal(row.freight_total);
            if (row.freight_payment_term === 'to_pay') {
                toPay += amt;
            } else if (row.freight_payment_term === 'paid') {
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

    const comparableValues = (): Record<string, string> => ({
        challanDate: formatDisplayDate(challanDate),
        fromStation: stationName(fromStationId),
        toStation: stationName(toStationId),
        vehicle: vehicleName(),
        driver: driverName(),
        toAccount: toAccountName(),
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
    const [originalSelected] = useState(selected);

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
                          selected,
                          eligibleBilties,
                      ),
                  ]
                : [],
    });

    const openReview = (dispatch: boolean) => {
        const formElement = document.getElementById(
            FORM_ID,
        ) as HTMLFormElement | null;
        if (formElement && !formElement.reportValidity()) {
            return;
        }
        setDispatchOnSave(dispatch);
        setConfirmErrors([]);
        setReview(buildReview(dispatch));
        setConfirmOpen(true);
    };

    const reloadEligible = (fromId: string, toId: string) => {
        if (mode !== 'create') {
            return;
        }
        setSelected([]);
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

    const toggle = (id: string) => {
        setSelected((current) =>
            current.includes(id)
                ? current.filter((value) => value !== id)
                : [...current, id],
        );
    };

    const filterStationOptions = useMemo(() => {
        const ids = new Set(
            eligibleBilties
                .map((row) => row.to_station_id)
                .filter((id): id is string => Boolean(id)),
        );

        return stations.filter((station) => ids.has(station.id));
    }, [eligibleBilties, stations]);

    const visibleEligible = useMemo(() => {
        if (
            loadFilterToStationId === LOAD_FILTER_ALL ||
            loadFilterToStationId === ''
        ) {
            return eligibleBilties;
        }

        return eligibleBilties.filter(
            (row) => row.to_station_id === loadFilterToStationId,
        );
    }, [eligibleBilties, loadFilterToStationId]);

    const visibleIds = visibleEligible.map((row) => row.id);
    const allVisibleSelected =
        visibleIds.length > 0 &&
        visibleIds.every((id) => selected.includes(id));
    const someVisibleSelected =
        visibleIds.some((id) => selected.includes(id)) && !allVisibleSelected;

    const selectAllVisible = () => {
        setSelected((current) => [...new Set([...current, ...visibleIds])]);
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

    const clearEligibleSelection = () => {
        setSelected([]);
    };

    const title =
        mode === 'create'
            ? 'Create Challan'
            : `Edit Draft Challan ${challan?.challan_number ?? ''}`;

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
                            openReview(false);

                            return false;
                        }}
                        onStart={() => setSubmitting(true)}
                        onFinish={() => {
                            submitAllowed.current = false;
                            setSubmitting(false);
                        }}
                        onSuccess={() => setConfirmOpen(false)}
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
                                    description="Stations, truck and driver"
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
                                    <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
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
                                        <div className="space-y-1 lg:col-span-2">
                                            <SearchableVehicleSelect
                                                id="vehicle_id"
                                                name="vehicle_id"
                                                label="Vehicle"
                                                options={vehicleOptions}
                                                searchUrl={
                                                    urls.vehicles_options
                                                }
                                                value={vehicleId}
                                                onValueChange={(
                                                    next,
                                                    option,
                                                ) => {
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
                                        </div>
                                        <div className="space-y-1 lg:col-span-2">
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
                                    </div>
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormSection
                                    step={2}
                                    title="Loading Items"
                                    description="Pending bookings and inward forward (crossing) GR lines on this challan"
                                    accent="parties"
                                    headRight={
                                        <div className="space-y-1">
                                            <Label htmlFor="load_filter_station">
                                                Load for station
                                            </Label>
                                            <select
                                                id="load_filter_station"
                                                className="h-9 w-full min-w-[10rem] rounded-md border border-input bg-background px-2 text-sm"
                                                value={loadFilterToStationId}
                                                onChange={(e) =>
                                                    setLoadFilterToStationId(
                                                        e.target.value,
                                                    )
                                                }
                                            >
                                                <option value={LOAD_FILTER_ALL}>
                                                    All destinations
                                                </option>
                                                {filterStationOptions.map(
                                                    (station) => (
                                                        <option
                                                            key={station.id}
                                                            value={station.id}
                                                        >
                                                            {station.name}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </div>
                                    }
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <Label required>
                                            GR / Bilty lines (
                                            {selectedRows.length} selected)
                                        </Label>
                                        <div className="flex gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={
                                                    visibleIds.length === 0 ||
                                                    allVisibleSelected
                                                }
                                                onClick={selectAllVisible}
                                            >
                                                Select All
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={selected.length === 0}
                                                onClick={clearEligibleSelection}
                                            >
                                                Clear
                                            </Button>
                                        </div>
                                    </div>
                                    {errors.lorry_receipt_ids ? (
                                        <p className="text-sm text-destructive">
                                            {errors.lorry_receipt_ids}
                                        </p>
                                    ) : null}
                                    <div className="-mx-3 -mb-3 overflow-x-auto border-t sm:-mx-4">
                                        <table className="w-full min-w-[840px] text-left text-sm">
                                            <thead className="border-b bg-muted/40 text-muted-foreground">
                                                <tr>
                                                    <th className="px-3 py-2">
                                                        <input
                                                            type="checkbox"
                                                            checked={
                                                                allVisibleSelected
                                                            }
                                                            ref={(el) => {
                                                                if (el) {
                                                                    el.indeterminate =
                                                                        someVisibleSelected;
                                                                }
                                                            }}
                                                            onChange={() => {
                                                                if (
                                                                    allVisibleSelected
                                                                ) {
                                                                    setSelected(
                                                                        (
                                                                            current,
                                                                        ) =>
                                                                            current.filter(
                                                                                (
                                                                                    id,
                                                                                ) =>
                                                                                    !visibleIds.includes(
                                                                                        id,
                                                                                    ),
                                                                            ),
                                                                    );
                                                                } else {
                                                                    selectAllVisible();
                                                                }
                                                            }}
                                                            disabled={
                                                                visibleIds.length ===
                                                                0
                                                            }
                                                            aria-label="Select all visible loading lines"
                                                        />
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Bilty / GR
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Customer
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Route
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Pkgs
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Weight
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Freight
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Type
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Term
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {visibleEligible.length ===
                                                0 ? (
                                                    <tr>
                                                        <td
                                                            colSpan={9}
                                                            className="px-3 py-6 text-center text-muted-foreground"
                                                        >
                                                            No eligible booking
                                                            or crossing lines
                                                            for this filter.
                                                        </td>
                                                    </tr>
                                                ) : (
                                                    visibleEligible.map(
                                                        (row) => (
                                                            <tr
                                                                key={row.id}
                                                                className="border-b last:border-0"
                                                            >
                                                                <td className="px-3 py-2">
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={selected.includes(
                                                                            row.id,
                                                                        )}
                                                                        onChange={() =>
                                                                            toggle(
                                                                                row.id,
                                                                            )
                                                                        }
                                                                        aria-label={`Select ${row.lr_number}`}
                                                                    />
                                                                    {selected.includes(
                                                                        row.id,
                                                                    ) ? (
                                                                        <input
                                                                            type="hidden"
                                                                            name="lorry_receipt_ids[]"
                                                                            value={
                                                                                row.id
                                                                            }
                                                                        />
                                                                    ) : null}
                                                                </td>
                                                                <td className="px-3 py-2 font-medium">
                                                                    {
                                                                        row.lr_number
                                                                    }
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {
                                                                        row.billing_customer_name
                                                                    }
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {
                                                                        row.from_station_name
                                                                    }{' '}
                                                                    →{' '}
                                                                    {
                                                                        row.to_station_name
                                                                    }
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {formatQuantity(
                                                                        row.packages,
                                                                    )}
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {formatKgAsMt(
                                                                        row.weight_kg,
                                                                    )}
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {formatAmount(
                                                                        row.freight_total,
                                                                    )}
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {row.is_transshipment
                                                                        ? 'Crossing'
                                                                        : 'Booking'}
                                                                </td>
                                                                <td className="px-3 py-2">
                                                                    {row.freight_payment_term_label ??
                                                                        freightTermLabel(
                                                                            row.freight_payment_term,
                                                                        )}
                                                                </td>
                                                            </tr>
                                                        ),
                                                    )
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormSection
                                    step={3}
                                    title="Charges & Total"
                                    description="Freight summary, settlement charges and challan total"
                                    accent="charges"
                                >
                                    <div className="grid gap-4 lg:grid-cols-2">
                                        <dl className="space-y-2 rounded-md border bg-muted/15 p-3 text-sm">
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Total packages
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
                                                    Total weight
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatKgAsMt(
                                                        String(
                                                            loadingSummary.weight,
                                                        ),
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    To Pay freight
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatAmount(
                                                        totalsPreview.toPay,
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Paid / advance
                                                </dt>
                                                <dd className="font-medium tabular-nums">
                                                    {formatAmount(
                                                        totalsPreview.paid,
                                                    )}
                                                </dd>
                                            </div>
                                            <div className="flex justify-between gap-2 border-t pt-2">
                                                <dt className="font-semibold">
                                                    Challan TOTAL
                                                </dt>
                                                <dd className="text-base font-bold text-[#2FB36F] tabular-nums">
                                                    {formatAmount(
                                                        totalsPreview.netTotal,
                                                    )}
                                                </dd>
                                            </div>
                                        </dl>
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <div className="space-y-1 sm:col-span-2">
                                                <SearchablePartySelect
                                                    id="to_account_party_id"
                                                    name="to_account_party_id"
                                                    label="To Account (Settlement)"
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
                                                <Label htmlFor="labour_charge">
                                                    Labour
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
                                                <Label htmlFor="crossing_freight">
                                                    Crossing Freight
                                                </Label>
                                                <NumericInput
                                                    id="crossing_freight"
                                                    name="crossing_freight"
                                                    decimals={2}
                                                    value={crossingFreight}
                                                    onChange={
                                                        setCrossingFreight
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="cartage_dalali_pf">
                                                    Cartage / Dalali / PF
                                                </Label>
                                                <NumericInput
                                                    id="cartage_dalali_pf"
                                                    name="cartage_dalali_pf"
                                                    decimals={2}
                                                    value={cartageDalaliPf}
                                                    onChange={
                                                        setCartageDalaliPf
                                                    }
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="gst_amount">
                                                    GST Amount
                                                </Label>
                                                <NumericInput
                                                    id="gst_amount"
                                                    name="gst_amount"
                                                    decimals={2}
                                                    value={gstAmount}
                                                    onChange={setGstAmount}
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="cash_payment">
                                                    Cash Payment (+)
                                                </Label>
                                                <NumericInput
                                                    id="cash_payment"
                                                    name="cash_payment"
                                                    decimals={2}
                                                    value={cashPayment}
                                                    onChange={setCashPayment}
                                                />
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="cash_received">
                                                    Cash Received (-)
                                                </Label>
                                                <NumericInput
                                                    id="cash_received"
                                                    name="cash_received"
                                                    decimals={2}
                                                    value={cashReceived}
                                                    onChange={setCashReceived}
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

                                {dispatchOnSave ? (
                                    <input
                                        type="hidden"
                                        name="dispatch"
                                        value="1"
                                    />
                                ) : null}
                                <PartloadBiltyFormActions>
                                    <Button
                                        type="button"
                                        disabled={
                                            processing || selected.length === 0
                                        }
                                        onClick={() => openReview(false)}
                                    >
                                        {mode === 'create'
                                            ? 'Review & Save Draft'
                                            : 'Review & Update Draft'}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        disabled={
                                            processing || selected.length === 0
                                        }
                                        onClick={() => openReview(true)}
                                    >
                                        {mode === 'create'
                                            ? 'Review & Dispatch'
                                            : 'Review Update & Dispatch'}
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
        </>
    );
}
