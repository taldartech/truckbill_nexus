import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, Link } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    QuickCreateStationSheet,
    type QuickCreatedStation,
} from '@/components/masters/quick-create-station-sheet';
import {
    PartloadMainChallanConfirmationDialog,
    type PartloadMainChallanFormReview,
} from '@/components/partload/partload-main-challan-dialogs';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import {
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatKgAsMt,
    formatQuantity,
} from '@/lib/display-format';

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

type EligibleChallan = {
    id: string;
    challan_number: string;
    challan_date: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    vehicle_registration: string | null;
    total_packages?: string;
    total_weight_kg?: string;
    to_pay_amount: string | null;
    paid_amount?: string | null;
    total_amount?: string | null;
};

export type MainChallanDetailForEdit = {
    id: string;
    main_challan_number: string;
    main_challan_date: string | null;
    from_station_id: string | null;
    to_station_id: string | null;
    vehicle_id: string | null;
    driver_party_id: string | null;
    truck_freight: string | null;
    labour_charge: string | null;
    kat: string | null;
    home_delivery_charge: string | null;
    other_charge: string | null;
    cash_received: string | null;
    cash_paid: string | null;
    crossing_freight: string | null;
    cartage_dalali_pf: string | null;
    gst_amount: string | null;
    remark: string | null;
};

export type PartloadMainChallanFormProps = {
    mode: 'create' | 'edit';
    mainChallan?: MainChallanDetailForEdit;
    selectedChallanIds?: string[];
    eligibleChallans: EligibleChallan[];
    stationOptions: StationOption[];
    vehicleOptions: VehicleSelectOption[];
    driverOptions: PartyOption[];
    permissions?: {
        can_create_masters?: boolean;
        can_quick_create_stations?: boolean;
        can_view_freight?: boolean;
        allowed_vehicle_ownerships?: string[];
    };
    urls: {
        store?: string;
        update?: string;
        show?: string;
        index: string;
        stations_store?: string;
        vehicles_store?: string;
        vehicles_options?: string;
        parties_store?: string;
        parties_options?: string;
    };
};

function numVal(raw: string | null | undefined): number {
    const parsed = Number.parseFloat(raw ?? '0');
    return Number.isFinite(parsed) ? parsed : 0;
}

const FORM_ID = 'partload-main-challan-form';

const MAIN_CHALLAN_COMPARISON_FIELDS: { key: string; label: string }[] = [
    { key: 'date', label: 'Main Challan Date' },
    { key: 'fromStation', label: 'From Station' },
    { key: 'toStation', label: 'To Station' },
    { key: 'vehicle', label: 'Vehicle' },
    { key: 'driver', label: 'Driver' },
    { key: 'truckFreight', label: 'Truck Freight' },
    { key: 'labourCharge', label: 'Labour' },
    { key: 'kat', label: 'Kat' },
    { key: 'homeDeliveryCharge', label: 'Home Delivery' },
    { key: 'otherCharge', label: 'Other Charge' },
    { key: 'crossingFreight', label: 'Crossing Freight' },
    { key: 'cartageDalaliPf', label: 'Cartage / Dalali / PF' },
    { key: 'gstAmount', label: 'GST Amount' },
    { key: 'cashPaid', label: 'Cash Paid' },
    { key: 'cashReceived', label: 'Cash Received' },
    { key: 'remark', label: 'Remark' },
    { key: 'toPay', label: 'To Pay Freight' },
    { key: 'netTotal', label: 'Main Challan TOTAL' },
];

const MAIN_CHALLAN_TOTAL_LABELS = new Set([
    'To Pay Freight',
    'Main Challan TOTAL',
]);

function challanChanges(
    originalIds: string[],
    currentIds: string[],
    rows: EligibleChallan[],
): ChangeReview[] {
    const describe = (id: string) => {
        const row = rows.find((candidate) => candidate.id === id);

        return row
            ? `${row.challan_number} · ${formatKgAsMt(row.total_weight_kg)} · To Pay ${formatAmount(row.to_pay_amount)}`
            : id;
    };

    return [
        ...currentIds
            .filter((id) => !originalIds.includes(id))
            .map((id): ChangeReview => ({
                label: 'Challan',
                previous: '—',
                next: describe(id),
                changeType: 'added',
                group: 'Consolidated Challans',
            })),
        ...originalIds
            .filter((id) => !currentIds.includes(id))
            .map((id): ChangeReview => ({
                label: 'Challan',
                previous: describe(id),
                next: '—',
                changeType: 'removed',
                group: 'Consolidated Challans',
            })),
    ];
}

export default function PartloadMainChallanForm({
    mode,
    mainChallan,
    selectedChallanIds,
    eligibleChallans,
    stationOptions: initialStations,
    vehicleOptions,
    driverOptions,
    permissions,
    urls,
}: PartloadMainChallanFormProps) {
    const [selected, setSelected] = useState<string[]>(
        selectedChallanIds ?? [],
    );
    const [stations, setStations] = useState(initialStations);
    const [mainChallanDate, setMainChallanDate] = useState(
        mainChallan?.main_challan_date ?? new Date().toISOString().slice(0, 10),
    );
    const [fromStationId, setFromStationId] = useState(
        mainChallan?.from_station_id ?? '',
    );
    const [toStationId, setToStationId] = useState(
        mainChallan?.to_station_id ?? '',
    );
    const [vehicleId, setVehicleId] = useState(mainChallan?.vehicle_id ?? '');
    const [driverPartyId, setDriverPartyId] = useState(
        mainChallan?.driver_party_id ?? '',
    );

    const [truckFreight, setTruckFreight] = useState(
        mainChallan?.truck_freight ?? '0',
    );
    const [labourCharge, setLabourCharge] = useState(
        mainChallan?.labour_charge ?? '0',
    );
    const [kat, setKat] = useState(mainChallan?.kat ?? '0');
    const [homeDeliveryCharge, setHomeDeliveryCharge] = useState(
        mainChallan?.home_delivery_charge ?? '0',
    );
    const [otherCharge, setOtherCharge] = useState(
        mainChallan?.other_charge ?? '0',
    );
    const [crossingFreight, setCrossingFreight] = useState(
        mainChallan?.crossing_freight ?? '0',
    );
    const [cartageDalaliPf, setCartageDalaliPf] = useState(
        mainChallan?.cartage_dalali_pf ?? '0',
    );
    const [gstAmount, setGstAmount] = useState(mainChallan?.gst_amount ?? '0');
    const [cashPaid, setCashPaid] = useState(mainChallan?.cash_paid ?? '0');
    const [cashReceived, setCashReceived] = useState(
        mainChallan?.cash_received ?? '0',
    );
    const [remark, setRemark] = useState(mainChallan?.remark ?? '');
    const [vehicleLabel, setVehicleLabel] = useState('');
    const [driverLabel, setDriverLabel] = useState('');

    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<PartloadMainChallanFormReview | null>(
        null,
    );
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [dispatchOnSave, setDispatchOnSave] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const [stationQuickCreateTarget, setStationQuickCreateTarget] = useState<
        'from' | 'to' | null
    >(null);

    const canQuickCreateStations =
        permissions?.can_quick_create_stations === true &&
        Boolean(urls.stations_store);
    const canCreateMasters = permissions?.can_create_masters === true;

    const selectedRows = useMemo(
        () => eligibleChallans.filter((row) => selected.includes(row.id)),
        [eligibleChallans, selected],
    );

    const totalsPreview = useMemo(() => {
        const toPay = selectedRows.reduce(
            (sum, row) => sum + numVal(row.to_pay_amount),
            0,
        );
        const paid = selectedRows.reduce(
            (sum, row) => sum + numVal(row.paid_amount),
            0,
        );
        const netTotal =
            toPay +
            numVal(crossingFreight) -
            numVal(labourCharge) -
            numVal(kat) -
            numVal(homeDeliveryCharge) -
            numVal(truckFreight) +
            numVal(cashPaid) -
            numVal(cashReceived) -
            numVal(otherCharge);

        return { toPay, paid, netTotal };
    }, [
        cashPaid,
        cashReceived,
        crossingFreight,
        homeDeliveryCharge,
        kat,
        labourCharge,
        otherCharge,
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

    const comparableValues = (): Record<string, string> => ({
        date: formatDisplayDate(mainChallanDate),
        fromStation: stationName(fromStationId),
        toStation: stationName(toStationId),
        vehicle: vehicleName(),
        driver: driverName(),
        truckFreight: formatAmount(truckFreight || 0),
        labourCharge: formatAmount(labourCharge || 0),
        kat: formatAmount(kat || 0),
        homeDeliveryCharge: formatAmount(homeDeliveryCharge || 0),
        otherCharge: formatAmount(otherCharge || 0),
        crossingFreight: formatAmount(crossingFreight || 0),
        cartageDalaliPf: formatAmount(cartageDalaliPf || 0),
        gstAmount: formatAmount(gstAmount || 0),
        cashPaid: formatAmount(cashPaid || 0),
        cashReceived: formatAmount(cashReceived || 0),
        remark: remark.trim(),
        toPay: formatAmount(totalsPreview.toPay),
        netTotal: formatAmount(totalsPreview.netTotal),
    });
    const [originalComparable] = useState(comparableValues);
    const [originalSelected] = useState(selected);

    const buildReview = (dispatch: boolean): PartloadMainChallanFormReview => ({
        mode,
        dispatch,
        challanNumber:
            mode === 'edit'
                ? (mainChallan?.main_challan_number ?? '')
                : 'Auto-generated on save',
        challanDate: mainChallanDate,
        from: stationName(fromStationId),
        to: stationName(toStationId),
        vehicle: vehicleName(),
        driver: driverName(),
        challans: selectedRows.map((row) => ({
            id: row.id,
            challanNumber: row.challan_number,
            challanDate: row.challan_date,
            from: row.from_station_name,
            to: row.to_station_name,
            vehicle: row.vehicle_registration,
            packages: row.total_packages ?? '0',
            weightKg: row.total_weight_kg ?? '0',
            toPay: row.to_pay_amount,
            paid: row.paid_amount ?? '0',
        })),
        settlement: {
            toPay: totalsPreview.toPay,
            paid: totalsPreview.paid,
            crossingFreight: numVal(crossingFreight),
            truckFreight: numVal(truckFreight),
            labourCharge: numVal(labourCharge),
            kat: numVal(kat),
            homeDeliveryCharge: numVal(homeDeliveryCharge),
            otherCharge: numVal(otherCharge),
            cashPaid: numVal(cashPaid),
            cashReceived: numVal(cashReceived),
            cartageDalaliPf: numVal(cartageDalaliPf),
            gstAmount: numVal(gstAmount),
            netTotal: totalsPreview.netTotal,
            settlementParty: null,
        },
        changes:
            mode === 'edit'
                ? [
                      ...diffScalarFields(
                          originalComparable,
                          comparableValues(),
                          MAIN_CHALLAN_COMPARISON_FIELDS,
                      ).map((change) =>
                          MAIN_CHALLAN_TOTAL_LABELS.has(change.label)
                              ? { ...change, bold: true }
                              : change,
                      ),
                      ...challanChanges(
                          originalSelected,
                          selected,
                          eligibleChallans,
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

    const toggle = (id: string) => {
        setSelected((current) =>
            current.includes(id)
                ? current.filter((value) => value !== id)
                : [...current, id],
        );
    };

    const eligibleIds = eligibleChallans.map((row) => row.id);
    const allEligibleSelected =
        eligibleIds.length > 0 &&
        eligibleIds.every((id) => selected.includes(id));
    const someEligibleSelected =
        eligibleIds.some((id) => selected.includes(id)) && !allEligibleSelected;

    const selectAllEligible = () => {
        setSelected(eligibleIds);
    };

    const clearEligibleSelection = () => {
        setSelected([]);
    };

    const title =
        mode === 'create'
            ? 'Create Main Challan'
            : `Edit Draft Main Challan ${mainChallan?.main_challan_number ?? ''}`;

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
                                    <Link href={urls.show}>
                                        View Main Challan
                                    </Link>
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
                        className="space-y-4 p-4"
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
                                <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
                                    <div className="space-y-1">
                                        <Label htmlFor="main_challan_date">
                                            Date
                                        </Label>
                                        <Input
                                            id="main_challan_date"
                                            name="main_challan_date"
                                            type="date"
                                            value={mainChallanDate}
                                            onChange={(e) =>
                                                setMainChallanDate(
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <div className="flex items-center justify-between gap-2">
                                            <Label
                                                htmlFor="from_station_id"
                                                required
                                            >
                                                From Station
                                            </Label>
                                            {canQuickCreateStations ? (
                                                <button
                                                    type="button"
                                                    className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                                    onClick={() =>
                                                        setStationQuickCreateTarget(
                                                            'from',
                                                        )
                                                    }
                                                >
                                                    + Add
                                                </button>
                                            ) : null}
                                        </div>
                                        <select
                                            id="from_station_id"
                                            name="from_station_id"
                                            required
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                            value={fromStationId}
                                            onChange={(e) =>
                                                setFromStationId(e.target.value)
                                            }
                                        >
                                            <option value="">Select</option>
                                            {stations.map((station) => (
                                                <option
                                                    key={station.id}
                                                    value={station.id}
                                                >
                                                    {station.name}
                                                </option>
                                            ))}
                                        </select>
                                        {errors.from_station_id ? (
                                            <p className="text-sm text-destructive">
                                                {errors.from_station_id}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="space-y-1">
                                        <div className="flex items-center justify-between gap-2">
                                            <Label
                                                htmlFor="to_station_id"
                                                required
                                            >
                                                To Station
                                            </Label>
                                            {canQuickCreateStations ? (
                                                <button
                                                    type="button"
                                                    className="text-xs font-medium text-[#2D8CFF] hover:underline"
                                                    onClick={() =>
                                                        setStationQuickCreateTarget(
                                                            'to',
                                                        )
                                                    }
                                                >
                                                    + Add
                                                </button>
                                            ) : null}
                                        </div>
                                        <select
                                            id="to_station_id"
                                            name="to_station_id"
                                            required
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                            value={toStationId}
                                            onChange={(e) =>
                                                setToStationId(e.target.value)
                                            }
                                        >
                                            <option value="">Select</option>
                                            {stations.map((station) => (
                                                <option
                                                    key={station.id}
                                                    value={station.id}
                                                >
                                                    {station.name}
                                                </option>
                                            ))}
                                        </select>
                                        {errors.to_station_id ? (
                                            <p className="text-sm text-destructive">
                                                {errors.to_station_id}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="space-y-1 lg:col-span-2">
                                        <SearchableVehicleSelect
                                            id="vehicle_id"
                                            name="vehicle_id"
                                            label="Vehicle"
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

                                    <div className="space-y-1">
                                        <Label htmlFor="truck_freight">
                                            Truck Freight
                                        </Label>
                                        <Input
                                            id="truck_freight"
                                            name="truck_freight"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={truckFreight}
                                            onChange={(e) =>
                                                setTruckFreight(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="labour_charge">
                                            Labour
                                        </Label>
                                        <Input
                                            id="labour_charge"
                                            name="labour_charge"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={labourCharge}
                                            onChange={(e) =>
                                                setLabourCharge(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="kat">Kat</Label>
                                        <Input
                                            id="kat"
                                            name="kat"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={kat}
                                            onChange={(e) =>
                                                setKat(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="home_delivery_charge">
                                            Home Delivery
                                        </Label>
                                        <Input
                                            id="home_delivery_charge"
                                            name="home_delivery_charge"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={homeDeliveryCharge}
                                            onChange={(e) =>
                                                setHomeDeliveryCharge(
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="other_charge">
                                            Other Charge
                                        </Label>
                                        <Input
                                            id="other_charge"
                                            name="other_charge"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={otherCharge}
                                            onChange={(e) =>
                                                setOtherCharge(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="crossing_freight">
                                            Crossing Freight
                                        </Label>
                                        <Input
                                            id="crossing_freight"
                                            name="crossing_freight"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={crossingFreight}
                                            onChange={(e) =>
                                                setCrossingFreight(
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="cartage_dalali_pf">
                                            Cartage / Dalali / PF
                                        </Label>
                                        <Input
                                            id="cartage_dalali_pf"
                                            name="cartage_dalali_pf"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={cartageDalaliPf}
                                            onChange={(e) =>
                                                setCartageDalaliPf(
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="gst_amount">
                                            GST Amount
                                        </Label>
                                        <Input
                                            id="gst_amount"
                                            name="gst_amount"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={gstAmount}
                                            onChange={(e) =>
                                                setGstAmount(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="cash_paid">
                                            Cash Paid (+)
                                        </Label>
                                        <Input
                                            id="cash_paid"
                                            name="cash_paid"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={cashPaid}
                                            onChange={(e) =>
                                                setCashPaid(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="cash_received">
                                            Cash Received (-)
                                        </Label>
                                        <Input
                                            id="cash_received"
                                            name="cash_received"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={cashReceived}
                                            onChange={(e) =>
                                                setCashReceived(e.target.value)
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1 md:col-span-2">
                                        <Label htmlFor="remark">Remark</Label>
                                        <Input
                                            id="remark"
                                            name="remark"
                                            value={remark}
                                            onChange={(e) =>
                                                setRemark(e.target.value)
                                            }
                                            placeholder="Optional remark"
                                        />
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 gap-3 rounded-md border bg-muted/20 p-3 text-sm sm:grid-cols-3">
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            To Pay Total
                                        </div>
                                        <div className="font-semibold">
                                            {formatAmount(totalsPreview.toPay)}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Paid Total
                                        </div>
                                        <div className="font-semibold">
                                            {formatAmount(totalsPreview.paid)}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Main Challan TOTAL
                                        </div>
                                        <div className="text-base font-bold text-[#2FB36F]">
                                            {formatAmount(
                                                totalsPreview.netTotal,
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <Label required>
                                            Eligible Challans (
                                            {selectedRows.length} selected)
                                        </Label>
                                        <div className="flex gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={
                                                    eligibleIds.length === 0 ||
                                                    allEligibleSelected
                                                }
                                                onClick={selectAllEligible}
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
                                    {errors.partload_challan_ids ? (
                                        <p className="text-sm text-destructive">
                                            {errors.partload_challan_ids}
                                        </p>
                                    ) : null}
                                    <div className="overflow-x-auto rounded-md border">
                                        <table className="w-full min-w-[720px] text-left text-sm">
                                            <thead className="border-b bg-muted/40 text-muted-foreground">
                                                <tr>
                                                    <th className="px-3 py-2">
                                                        <input
                                                            type="checkbox"
                                                            checked={
                                                                allEligibleSelected
                                                            }
                                                            ref={(el) => {
                                                                if (el) {
                                                                    el.indeterminate =
                                                                        someEligibleSelected;
                                                                }
                                                            }}
                                                            onChange={() => {
                                                                if (
                                                                    allEligibleSelected
                                                                ) {
                                                                    clearEligibleSelection();
                                                                } else {
                                                                    selectAllEligible();
                                                                }
                                                            }}
                                                            disabled={
                                                                eligibleIds.length ===
                                                                0
                                                            }
                                                            aria-label="Select all eligible challans"
                                                        />
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Challan
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Route
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Vehicle
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Pkgs
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        To Pay
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {eligibleChallans.map((row) => (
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
                                                                aria-label={`Select ${row.challan_number}`}
                                                            />
                                                        </td>
                                                        <td className="px-3 py-2 font-medium">
                                                            {row.challan_number}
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
                                                            {
                                                                row.vehicle_registration
                                                            }
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            {formatQuantity(
                                                                row.total_packages ??
                                                                    '0',
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            {formatAmount(
                                                                row.to_pay_amount,
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                                {eligibleChallans.length ===
                                                0 ? (
                                                    <tr>
                                                        <td
                                                            className="px-3 py-6 text-muted-foreground"
                                                            colSpan={6}
                                                        >
                                                            No Draft Challans
                                                            available for
                                                            consolidation.
                                                        </td>
                                                    </tr>
                                                ) : null}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                {selectedRows.map((row) => (
                                    <input
                                        key={row.id}
                                        type="hidden"
                                        name="partload_challan_ids[]"
                                        value={row.id}
                                    />
                                ))}

                                {dispatchOnSave ? (
                                    <input
                                        type="hidden"
                                        name="dispatch"
                                        value="1"
                                    />
                                ) : null}
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        type="button"
                                        disabled={
                                            processing ||
                                            selectedRows.length === 0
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
                                            processing ||
                                            selectedRows.length === 0
                                        }
                                        onClick={() => openReview(true)}
                                    >
                                        {mode === 'create'
                                            ? 'Review & Dispatch'
                                            : 'Review Update & Dispatch'}
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </AppIndexListCard>
            </AppIndexPage>

            <PartloadMainChallanConfirmationDialog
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

            {stationQuickCreateTarget && urls.stations_store ? (
                <QuickCreateStationSheet
                    open={stationQuickCreateTarget !== null}
                    onOpenChange={(next) => {
                        if (!next) {
                            setStationQuickCreateTarget(null);
                        }
                    }}
                    storeUrl={urls.stations_store}
                    onCreated={(station: QuickCreatedStation) => {
                        setStations((current) =>
                            current.some((row) => row.id === station.id)
                                ? current
                                : [
                                      ...current,
                                      {
                                          id: station.id,
                                          name: station.name,
                                      },
                                  ],
                        );
                        if (stationQuickCreateTarget === 'from') {
                            setFromStationId(station.id);
                        } else {
                            setToStationId(station.id);
                        }
                        setStationQuickCreateTarget(null);
                    }}
                />
            ) : null}
        </>
    );
}
