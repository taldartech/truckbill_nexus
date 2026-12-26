import type { FormComponentRef } from '@inertiajs/core';
import { Form, Head, Link } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import { CREATE_FORM_KEYS } from '@/lib/create-form-draft';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import { diffScalarFields } from '@/components/form-confirmation/diff';
import type { ChangeReview } from '@/components/form-confirmation/types';
import {
    PartloadMainChallanConfirmationDialog,
    type PartloadMainChallanFormReview,
} from '@/components/partload/partload-main-challan-dialogs';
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
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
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
    crossing_freight?: string | null;
    cartage_dalali_pf?: string | null;
    labour_charge?: string | null;
    kat?: string | null;
    home_delivery_charge?: string | null;
    truck_freight?: string | null;
    cash_received?: string | null;
    cash_paid?: string | null;
    gst_amount?: string | null;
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
    to_account_party_id: string | null;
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
    toAccountPartyOptions?: PartyOption[];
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

function money(value: number): string {
    return (Math.round(value * 100) / 100).toFixed(2);
}

function sumCharge(
    rows: EligibleChallan[],
    key: keyof EligibleChallan,
): string {
    const total = rows.reduce(
        (sum, row) => sum + numVal(row[key] as string | null | undefined),
        0,
    );

    return money(total);
}

const FORM_ID = 'partload-main-challan-form';

type PartloadMainChallanCreateDraft = {
    selected: string[];
    mainChallanDate: string;
    fromStationId: string;
    toStationId: string;
    vehicleId: string;
    driverPartyId: string;
    truckFreight: string;
    labourCharge: string;
    kat: string;
    homeDeliveryCharge: string;
    cashPaid: string;
    cashReceived: string;
    toAccountPartyId: string;
    remark: string;
};

const MAIN_CHALLAN_COMPARISON_FIELDS: { key: string; label: string }[] = [
    { key: 'date', label: 'Main Challan Date' },
    { key: 'fromStation', label: 'From Station' },
    { key: 'toStation', label: 'To Station' },
    { key: 'vehicle', label: 'Vehicle' },
    { key: 'driver', label: 'Driver' },
    { key: 'labourCharge', label: 'Labour Commission' },
    { key: 'kat', label: 'Kat' },
    { key: 'homeDeliveryCharge', label: 'Home Delivery' },
    { key: 'truckFreight', label: 'Truck Freight' },
    { key: 'cashReceived', label: 'Cash Receive' },
    { key: 'cashPaid', label: 'Cash Paid' },
    { key: 'crossingFreight', label: 'Crossing Freight' },
    { key: 'cartageDalaliPf', label: 'Cartage / Dalali / PF' },
    { key: 'gstAmount', label: 'GST Tax' },
    { key: 'remark', label: 'Remark' },
    { key: 'toPay', label: 'To Pay Freight' },
    { key: 'netTotal', label: 'Main Challan TOTAL' },
    { key: 'toAccount', label: 'To (Account)' },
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
            ? `${row.challan_number} · ${formatWeightKg(row.total_weight_kg)} · To Pay ${formatAmount(row.to_pay_amount)}`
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
    toAccountPartyOptions = [],
    permissions,
    urls,
}: PartloadMainChallanFormProps) {
    const draftContext = (selectedChallanIds ?? []).slice().sort().join(',');
    const restored = useRestoredCreateFormDraft<PartloadMainChallanCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.partloadMainChallans,
        draftContext,
    );
    const initialRows = eligibleChallans.filter((row) =>
        (selectedChallanIds ?? []).includes(row.id),
    );
    const seededCharge = (
        key: keyof EligibleChallan,
        saved: string | null | undefined,
    ) => (mode === 'edit' ? (saved ?? '0') : sumCharge(initialRows, key));
    const [selected, setSelected] = useState<string[]>(() => {
        if ((selectedChallanIds ?? []).length > 0) {
            return selectedChallanIds ?? [];
        }

        return restored?.selected ?? [];
    });
    const [stations, setStations] = useState(initialStations);
    const [mainChallanDate, setMainChallanDate] = useState(
        restored?.mainChallanDate ??
            mainChallan?.main_challan_date ??
            new Date().toISOString().slice(0, 10),
    );
    const [fromStationId, setFromStationId] = useState(
        restored?.fromStationId ?? mainChallan?.from_station_id ?? '',
    );
    const [toStationId, setToStationId] = useState(
        restored?.toStationId ?? mainChallan?.to_station_id ?? '',
    );
    const [vehicleId, setVehicleId] = useState(
        restored?.vehicleId ?? mainChallan?.vehicle_id ?? '',
    );
    const [driverPartyId, setDriverPartyId] = useState(
        restored?.driverPartyId ?? mainChallan?.driver_party_id ?? '',
    );

    const [truckFreight, setTruckFreight] = useState(
        restored?.truckFreight ??
            seededCharge('truck_freight', mainChallan?.truck_freight),
    );
    const [labourCharge, setLabourCharge] = useState(
        restored?.labourCharge ??
            seededCharge('labour_charge', mainChallan?.labour_charge),
    );
    const [kat, setKat] = useState(
        restored?.kat ?? seededCharge('kat', mainChallan?.kat),
    );
    const [homeDeliveryCharge, setHomeDeliveryCharge] = useState(
        restored?.homeDeliveryCharge ??
            seededCharge(
                'home_delivery_charge',
                mainChallan?.home_delivery_charge,
            ),
    );
    const [cashPaid, setCashPaid] = useState(
        restored?.cashPaid ?? seededCharge('cash_paid', mainChallan?.cash_paid),
    );
    const [cashReceived, setCashReceived] = useState(
        restored?.cashReceived ??
            seededCharge('cash_received', mainChallan?.cash_received),
    );
    const [toAccountPartyId, setToAccountPartyId] = useState(
        restored?.toAccountPartyId ?? mainChallan?.to_account_party_id ?? '',
    );
    const [remark, setRemark] = useState(
        restored?.remark ?? mainChallan?.remark ?? '',
    );
    const [vehicleLabel, setVehicleLabel] = useState('');
    const [driverLabel, setDriverLabel] = useState('');
    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.partloadMainChallans,
        contextId: draftContext,
        formId: FORM_ID,
        watch: {
            selected,
            mainChallanDate,
            fromStationId,
            toStationId,
            vehicleId,
            driverPartyId,
            truckFreight,
            labourCharge,
            kat,
            homeDeliveryCharge,
            cashPaid,
            cashReceived,
            toAccountPartyId,
            remark,
        },
        getSnapshot: () =>
            ({
                selected,
                mainChallanDate,
                fromStationId,
                toStationId,
                vehicleId,
                driverPartyId,
                truckFreight,
                labourCharge,
                kat,
                homeDeliveryCharge,
                cashPaid,
                cashReceived,
                toAccountPartyId,
                remark,
            }) satisfies PartloadMainChallanCreateDraft,
    });

    const formRef = useRef<FormComponentRef>(null);
    const submitAllowed = useRef(false);
    const [review, setReview] = useState<PartloadMainChallanFormReview | null>(
        null,
    );
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);
    const [addChallanId, setAddChallanId] = useState('');

    const canQuickCreateStations =
        permissions?.can_quick_create_stations === true &&
        Boolean(urls.stations_store);
    const canCreateMasters = permissions?.can_create_masters === true;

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

    const selectedRows = useMemo(
        () =>
            selected
                .map((id) => eligibleChallans.find((row) => row.id === id))
                .filter((row): row is EligibleChallan => row !== undefined),
        [eligibleChallans, selected],
    );

    const unusedChallanOptions = useMemo((): ComboboxOption[] => {
        const selectedSet = new Set(selected);

        return eligibleChallans
            .filter((row) => !selectedSet.has(row.id))
            .map((row) => ({
                id: row.id,
                label: row.challan_number,
                description: row.to_station_name ?? '—',
            }));
    }, [eligibleChallans, selected]);

    const derived = useMemo(
        () => ({
            packages: selectedRows.reduce(
                (sum, row) => sum + numVal(row.total_packages),
                0,
            ),
            weight: selectedRows.reduce(
                (sum, row) => sum + numVal(row.total_weight_kg),
                0,
            ),
            toPay: selectedRows.reduce(
                (sum, row) => sum + numVal(row.to_pay_amount),
                0,
            ),
            paid: selectedRows.reduce(
                (sum, row) => sum + numVal(row.paid_amount),
                0,
            ),
            crossing: selectedRows.reduce(
                (sum, row) => sum + numVal(row.crossing_freight),
                0,
            ),
            cartage: selectedRows.reduce(
                (sum, row) => sum + numVal(row.cartage_dalali_pf),
                0,
            ),
            gst: selectedRows.reduce(
                (sum, row) => sum + numVal(row.gst_amount),
                0,
            ),
        }),
        [selectedRows],
    );

    const netTotal =
        derived.toPay +
        derived.crossing -
        numVal(labourCharge) -
        numVal(kat) -
        numVal(homeDeliveryCharge) -
        numVal(truckFreight) +
        numVal(cashPaid) -
        numVal(cashReceived);
    const totalBalanceType = netTotal >= 0 ? 'Dr' : 'Cr';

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
        date: formatDisplayDate(mainChallanDate),
        fromStation: stationName(fromStationId),
        toStation: stationName(toStationId),
        vehicle: vehicleName(),
        driver: driverName(),
        labourCharge: formatAmount(labourCharge || 0),
        kat: formatAmount(kat || 0),
        homeDeliveryCharge: formatAmount(homeDeliveryCharge || 0),
        truckFreight: formatAmount(truckFreight || 0),
        cashReceived: formatAmount(cashReceived || 0),
        cashPaid: formatAmount(cashPaid || 0),
        crossingFreight: formatAmount(derived.crossing),
        cartageDalaliPf: formatAmount(derived.cartage),
        gstAmount: formatAmount(derived.gst),
        remark: remark.trim(),
        toPay: formatAmount(derived.toPay),
        netTotal: `${formatAmount(netTotal)} ${totalBalanceType}`,
        toAccount: toAccountName() || '—',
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
            toPay: derived.toPay,
            paid: derived.paid,
            crossingFreight: derived.crossing,
            truckFreight: numVal(truckFreight),
            labourCharge: numVal(labourCharge),
            kat: numVal(kat),
            homeDeliveryCharge: numVal(homeDeliveryCharge),
            otherCharge: null,
            cashPaid: numVal(cashPaid),
            cashReceived: numVal(cashReceived),
            cartageDalaliPf: derived.cartage,
            gstAmount: derived.gst,
            netTotal,
            totalBalanceType,
            settlementParty: toAccountName() || null,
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

    const bumpCharge = (
        current: string,
        raw: string | null | undefined,
        direction: 1 | -1,
    ) => money(numVal(current) + direction * numVal(raw));

    const adjustCharges = (row: EligibleChallan, direction: 1 | -1) => {
        setLabourCharge((current) =>
            bumpCharge(current, row.labour_charge, direction),
        );
        setKat((current) => bumpCharge(current, row.kat, direction));
        setHomeDeliveryCharge((current) =>
            bumpCharge(current, row.home_delivery_charge, direction),
        );
        setTruckFreight((current) =>
            bumpCharge(current, row.truck_freight, direction),
        );
        setCashReceived((current) =>
            bumpCharge(current, row.cash_received, direction),
        );
        setCashPaid((current) => bumpCharge(current, row.cash_paid, direction));
    };

    const addChallanLine = (id: string) => {
        if (!id || selected.includes(id)) {
            return;
        }
        const row = eligibleChallans.find((candidate) => candidate.id === id);
        if (!row) {
            return;
        }
        adjustCharges(row, 1);
        setSelected((current) => [...current, id]);
        setAddChallanId('');
    };

    const removeChallanLine = (id: string) => {
        const row = eligibleChallans.find((candidate) => candidate.id === id);
        if (!row || !selected.includes(id)) {
            return;
        }
        adjustCharges(row, -1);
        setSelected((current) => current.filter((value) => value !== id));
    };

    const title =
        mode === 'create'
            ? 'Create Main Challan'
            : `Edit Main Challan ${mainChallan?.main_challan_number ?? ''}`;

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
                                        <div className="flex flex-wrap items-end gap-3">
                                            <div className="space-y-1">
                                                <span className="text-xs text-muted-foreground">
                                                    Main Challan No.
                                                </span>
                                                <div className="text-sm font-semibold">
                                                    {mode === 'edit'
                                                        ? (mainChallan?.main_challan_number ??
                                                          '—')
                                                        : 'Assigned on save'}
                                                </div>
                                            </div>
                                            <div className="space-y-1">
                                                <Label htmlFor="main_challan_date">
                                                    Date
                                                </Label>
                                                <Input
                                                    id="main_challan_date"
                                                    name="main_challan_date"
                                                    type="date"
                                                    className="h-9 w-40"
                                                    value={mainChallanDate}
                                                    onChange={(e) =>
                                                        setMainChallanDate(
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </div>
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
                                    title="Linked Challans"
                                    accent="parties"
                                    headRight={
                                        <div className="min-w-[14rem] space-y-1">
                                            <SearchableCombobox
                                                id="add_partload_challan"
                                                name="add_partload_challan_display"
                                                label="Add Challan"
                                                options={unusedChallanOptions}
                                                value={addChallanId}
                                                onValueChange={(id) => {
                                                    if (id) {
                                                        addChallanLine(id);
                                                    } else {
                                                        setAddChallanId('');
                                                    }
                                                }}
                                                disabled={
                                                    eligibleChallans.length ===
                                                    0
                                                }
                                                placeholder="Search challan…"
                                                emptyMessage={
                                                    selected.length > 0 &&
                                                    unusedChallanOptions.length ===
                                                        0
                                                        ? 'All eligible challans are already linked.'
                                                        : 'No Created Challans available.'
                                                }
                                            />
                                        </div>
                                    }
                                >
                                    <p className="text-sm text-muted-foreground">
                                        {selectedRows.length} challan
                                        {selectedRows.length === 1
                                            ? ''
                                            : 's'}{' '}
                                        linked.
                                    </p>
                                    {errors.partload_challan_ids ? (
                                        <p className="text-sm text-destructive">
                                            {errors.partload_challan_ids}
                                        </p>
                                    ) : null}

                                    <div className="-mx-3 -mb-3 overflow-x-auto border-t sm:-mx-4">
                                        <table className="w-full min-w-[980px] text-left text-sm">
                                            <thead className="border-b bg-muted/40 text-muted-foreground">
                                                <tr>
                                                    <th className="w-12 px-3 py-2 font-medium">
                                                        Sr.
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Challan No.
                                                    </th>
                                                    <th className="px-3 py-2 font-medium">
                                                        Station (To)
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Packages
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Weight (KG)
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        To Pay
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Paid/Adv
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Crossing
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Cartage
                                                    </th>
                                                    <th className="px-3 py-2 text-right font-medium">
                                                        Labour
                                                    </th>
                                                    <th className="w-20 px-3 py-2 font-medium">
                                                        Remove
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {selectedRows.map(
                                                    (row, index) => (
                                                        <tr
                                                            key={row.id}
                                                            className="border-b last:border-0"
                                                        >
                                                            <td className="px-3 py-2 text-muted-foreground tabular-nums">
                                                                {index + 1}
                                                            </td>
                                                            <td className="px-3 py-2 font-medium">
                                                                {
                                                                    row.challan_number
                                                                }
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                {row.to_station_name ??
                                                                    '—'}
                                                            </td>
                                                            <td className="px-3 py-2 text-right tabular-nums">
                                                                {formatQuantity(
                                                                    row.total_packages ??
                                                                        '0',
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-right tabular-nums">
                                                                {formatQuantity(
                                                                    row.total_weight_kg ??
                                                                        '0',
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-right tabular-nums">
                                                                {formatAmount(
                                                                    row.to_pay_amount,
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-right tabular-nums">
                                                                {formatAmount(
                                                                    row.paid_amount,
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-right tabular-nums">
                                                                {formatAmount(
                                                                    row.crossing_freight,
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-right tabular-nums">
                                                                {formatAmount(
                                                                    row.cartage_dalali_pf,
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-right tabular-nums">
                                                                {formatAmount(
                                                                    row.labour_charge,
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2">
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="sm"
                                                                    onClick={() =>
                                                                        removeChallanLine(
                                                                            row.id,
                                                                        )
                                                                    }
                                                                >
                                                                    Remove
                                                                </Button>
                                                            </td>
                                                        </tr>
                                                    ),
                                                )}
                                                {selectedRows.length === 0 ? (
                                                    <tr>
                                                        <td
                                                            className="px-3 py-6 text-center text-muted-foreground"
                                                            colSpan={11}
                                                        >
                                                            {eligibleChallans.length ===
                                                            0
                                                                ? 'No Created Challans available. Save a Challan first, then add it here.'
                                                                : 'Search and add challans using Add Challan above.'}
                                                        </td>
                                                    </tr>
                                                ) : null}
                                            </tbody>
                                        </table>
                                    </div>
                                </PartloadBiltyFormSection>

                                <PartloadBiltyFormSection
                                    step={3}
                                    title="Charges & Total"
                                    accent="charges"
                                >
                                    <div className="grid gap-4 lg:grid-cols-2">
                                        <div className="space-y-2">
                                            {(
                                                [
                                                    [
                                                        'Total Weight (KG)',
                                                        formatQuantity(
                                                            String(
                                                                derived.weight,
                                                            ),
                                                        ),
                                                    ],
                                                    [
                                                        'Total Nugs',
                                                        formatQuantity(
                                                            String(
                                                                derived.packages,
                                                            ),
                                                        ),
                                                    ],
                                                    [
                                                        'To Pay',
                                                        formatAmount(
                                                            derived.toPay,
                                                        ),
                                                    ],
                                                    [
                                                        'Paid/Adv',
                                                        formatAmount(
                                                            derived.paid,
                                                        ),
                                                    ],
                                                    [
                                                        'Crossing Freight',
                                                        formatAmount(
                                                            derived.crossing,
                                                        ),
                                                    ],
                                                    [
                                                        'Cartage / Dalali / PF',
                                                        formatAmount(
                                                            derived.cartage,
                                                        ),
                                                    ],
                                                    [
                                                        'GST Tax',
                                                        formatAmount(
                                                            derived.gst,
                                                        ),
                                                    ],
                                                ] as const
                                            ).map(([label, value]) => (
                                                <div
                                                    key={label}
                                                    className="flex items-center justify-between gap-3"
                                                >
                                                    <span className="text-sm text-muted-foreground">
                                                        {label}
                                                    </span>
                                                    <span className="min-w-28 rounded-md border bg-muted/40 px-2 py-1 text-right text-sm font-semibold tabular-nums">
                                                        {value}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>
                                        <div className="space-y-2">
                                            {(
                                                [
                                                    [
                                                        'labour_charge',
                                                        'Labour Commission',
                                                        labourCharge,
                                                        setLabourCharge,
                                                    ],
                                                    ['kat', 'Kat', kat, setKat],
                                                    [
                                                        'home_delivery_charge',
                                                        'Home Delivery',
                                                        homeDeliveryCharge,
                                                        setHomeDeliveryCharge,
                                                    ],
                                                    [
                                                        'truck_freight',
                                                        'Truck Freight',
                                                        truckFreight,
                                                        setTruckFreight,
                                                    ],
                                                    [
                                                        'cash_received',
                                                        'Cash Receive',
                                                        cashReceived,
                                                        setCashReceived,
                                                    ],
                                                    [
                                                        'cash_paid',
                                                        'Cash Paid',
                                                        cashPaid,
                                                        setCashPaid,
                                                    ],
                                                ] as const
                                            ).map(
                                                ([
                                                    id,
                                                    label,
                                                    value,
                                                    onChange,
                                                ]) => (
                                                    <div
                                                        key={id}
                                                        className="flex items-center justify-between gap-3"
                                                    >
                                                        <Label htmlFor={id}>
                                                            {label}
                                                        </Label>
                                                        <NumericInput
                                                            decimals={2}
                                                            min={0}
                                                            id={id}
                                                            name={id}
                                                            className="w-36"
                                                            value={value}
                                                            onChange={onChange}
                                                        />
                                                    </div>
                                                ),
                                            )}
                                            <div className="flex items-center justify-between gap-3 border-t pt-2">
                                                <span className="text-sm font-semibold">
                                                    TOTAL
                                                </span>
                                                <div className="flex items-center gap-2">
                                                    <span className="rounded border px-1.5 py-0.5 text-xs font-semibold uppercase tabular-nums">
                                                        {totalBalanceType}
                                                    </span>
                                                    <span
                                                        className={`min-w-28 text-right text-base font-bold tabular-nums ${netTotal < 0 ? 'text-destructive' : 'text-[#2FB36F]'}`}
                                                    >
                                                        {formatAmount(netTotal)}
                                                    </span>
                                                </div>
                                            </div>
                                            <div className="space-y-1 pt-1">
                                                <SearchablePartySelect
                                                    id="to_account_party_id"
                                                    name="to_account_party_id"
                                                    label="To (Account)"
                                                    options={
                                                        toAccountPartyOptions
                                                    }
                                                    searchUrl={
                                                        urls.parties_options
                                                    }
                                                    role="transporter"
                                                    value={toAccountPartyId}
                                                    onValueChange={
                                                        setToAccountPartyId
                                                    }
                                                    createStoreUrl={
                                                        canCreateMasters
                                                            ? urls.parties_store
                                                            : undefined
                                                    }
                                                    emptyMessage="No settlement accounts."
                                                    error={
                                                        errors.to_account_party_id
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
                                        placeholder="Enter remark"
                                    />
                                    {errors.remark ? (
                                        <p className="text-sm text-destructive">
                                            {errors.remark}
                                        </p>
                                    ) : null}
                                </PartloadBiltyFormSection>

                                {selectedRows.map((row) => (
                                    <input
                                        key={row.id}
                                        type="hidden"
                                        name="partload_challan_ids[]"
                                        value={row.id}
                                    />
                                ))}

                                <PartloadBiltyFormActions>
                                    <CreateFormDraftClearButton
                                        enabled={mode === 'create'}
                                        disabled={processing}
                                        onClear={draft.clearDraftAndReload}
                                    />
                                    <Button asChild variant="outline" size="sm">
                                        <Link href={urls.index}>Cancel</Link>
                                    </Button>
                                    <Button
                                        type="button"
                                        disabled={
                                            processing ||
                                            selectedRows.length === 0
                                        }
                                        onClick={() => openReview()}
                                    >
                                        {mode === 'create'
                                            ? 'Review & Save Main Challan'
                                            : 'Review & Update Main Challan'}
                                    </Button>
                                </PartloadBiltyFormActions>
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
        </>
    );
}
