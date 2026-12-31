import { Link, router } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useCallback, useMemo, useState } from 'react';
import { CreateFormDraftClearButton } from '@/components/create-form-draft-actions';
import {
    PartloadInwardConfirmationDialog,
    type PartloadInwardReview,
} from '@/components/partload/partload-inward-confirmation-dialog';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import {
    SearchableStationSelect,
    type StationSelectOption,
} from '@/components/searchable-station-select';
import {
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NumericInput } from '@/components/numeric-input';
import { formatWeightKg, formatQuantity } from '@/lib/display-format';
import {
    CREATE_FORM_KEYS,
    mergeCreateFormDraft,
} from '@/lib/create-form-draft';
import { formatInr } from '@/lib/money';
import {
    useCreateFormDraftAutosave,
    useRestoredCreateFormDraft,
} from '@/hooks/use-create-form-draft';
import {
    PartloadBiltyFormActions,
    PartloadBiltyFormSection,
} from '@/pages/partload/bilties/partload-bilty-form-sections';

export type BasisOfBooking = 'Paid' | 'To Pay';

export type InwardRegisterLine = {
    clientKey?: string;
    id?: string;
    gr_number: string;
    gr_date: string;
    from_station_id: string;
    to_station_id: string;
    consignor_party_id: string;
    consignee_party_id: string;
    goods_type_id: string;
    packages: string;
    weight_kg: string;
    basis_of_booking: BasisOfBooking;
    freight: string;
    home_delivery_charge: string;
    private_marka: string;
    agent_party_id: string;
    locked?: boolean;
    status?: string | null;
    status_label?: string | null;
    has_delivery_receipt?: boolean;
    consignor_name?: string | null;
    consignee_name?: string | null;
    goods_name?: string | null;
    agent_name?: string | null;
    from_station_name?: string | null;
    to_station_name?: string | null;
};

export type InwardRegisterDetail = {
    id: string;
    inward_number: string;
    inward_date: string | null;
    from_station_id: string | null;
    to_station_id: string | null;
    challan_number: string | null;
    challan_date: string | null;
    vehicle_id: string | null;
    driver_party_id: string | null;
    driver_name: string | null;
    lines: InwardRegisterLine[];
};

export type PartloadInwardRegisterFormUrls = {
    index: string;
    store?: string;
    update?: string;
    stations_options?: string;
    vehicles_options?: string;
    parties_options?: string;
    goods_types_store?: string | null;
};

export type PartloadInwardRegisterFormProps = {
    mode: 'create' | 'edit';
    nextInwardNumber?: string;
    defaultDate: string;
    defaultToStationId?: string | null;
    inward?: InwardRegisterDetail;
    stationOptions: StationSelectOption[];
    vehicleOptions: VehicleSelectOption[];
    driverOptions: PartyOption[];
    partyOptions: PartyOption[];
    agentOptions: PartyOption[];
    goodsTypes: Array<{ id: string; name: string }>;
    urls: PartloadInwardRegisterFormUrls;
};

const BASIS_OPTIONS: ComboboxOption[] = [
    { id: 'Paid', label: 'Paid' },
    { id: 'To Pay', label: 'To Pay' },
];

const FORM_ID = 'partload-inward-register-form';

function newClientKey(): string {
    return `entry-${crypto.randomUUID()}`;
}

function dispositionForLine(
    lineToStationId: string,
    headerToStationId: string,
): 'delivery' | 'forward' {
    return lineToStationId === headerToStationId ? 'delivery' : 'forward';
}

function stationLabel(
    stationId: string,
    stations: StationSelectOption[],
    fallback?: string | null,
): string {
    if (fallback?.trim()) {
        return fallback.trim();
    }

    return (
        stations.find((station) => station.id === stationId)?.name?.trim() ??
        '—'
    );
}

function partyLabel(
    partyId: string,
    parties: PartyOption[],
    fallback?: string | null,
): string {
    if (fallback?.trim()) {
        return fallback.trim();
    }

    return parties.find((party) => party.id === partyId)?.name?.trim() ?? '—';
}

function goodsLabel(
    goodsTypeId: string,
    goodsTypes: Array<{ id: string; name: string }>,
    fallback?: string | null,
): string {
    if (fallback?.trim()) {
        return fallback.trim();
    }

    return (
        goodsTypes.find((item) => item.id === goodsTypeId)?.name?.trim() ?? '—'
    );
}

type EntryDraft = Omit<InwardRegisterLine, 'clientKey' | 'id' | 'locked'>;

type PartloadInwardCreateDraft = {
    inwardDate: string;
    fromStationId: string;
    toStationId: string;
    challanNumber: string;
    challanDate: string;
    vehicleId: string;
    driverPartyId: string;
    driverName: string;
    entries: InwardRegisterLine[];
    entryDraft: EntryDraft;
};

function emptyEntryDraft(
    today: string,
    fromStationId: string,
    basis: BasisOfBooking,
): EntryDraft {
    return {
        gr_number: '',
        gr_date: today,
        from_station_id: fromStationId,
        to_station_id: '',
        consignor_party_id: '',
        consignee_party_id: '',
        goods_type_id: '',
        packages: '',
        weight_kg: '',
        basis_of_booking: basis,
        freight: '',
        home_delivery_charge: '',
        private_marka: '',
        agent_party_id: '',
    };
}

function freightTotals(
    lines: InwardRegisterLine[],
    headerToStationId: string,
): { packages: number; delivery: number; crossing: number } {
    return lines.reduce(
        (sum, line) => {
            const packages = Number(line.packages) || 0;
            const freight = Number(line.freight) || 0;
            sum.packages += packages;
            if (
                dispositionForLine(line.to_station_id, headerToStationId) ===
                'delivery'
            ) {
                sum.delivery += freight;
            } else {
                sum.crossing += freight;
            }

            return sum;
        },
        { packages: 0, delivery: 0, crossing: 0 },
    );
}

function lineIsLocked(line: InwardRegisterLine): boolean {
    return Boolean(
        line.locked || line.status === 'challaned' || line.has_delivery_receipt,
    );
}

function mapInwardLineToRow(line: InwardRegisterLine): InwardRegisterLine {
    return {
        ...line,
        clientKey: line.clientKey || newClientKey(),
    };
}

export function PartloadInwardRegisterForm({
    mode,
    nextInwardNumber,
    defaultDate,
    defaultToStationId,
    inward,
    stationOptions,
    vehicleOptions,
    driverOptions,
    partyOptions,
    agentOptions,
    goodsTypes,
    urls,
}: PartloadInwardRegisterFormProps) {
    const today = defaultDate;
    const inwardPreview =
        mode === 'create'
            ? (nextInwardNumber ?? '—')
            : (inward?.inward_number ?? '—');
    const restored = useRestoredCreateFormDraft<PartloadInwardCreateDraft>(
        mode === 'create',
        CREATE_FORM_KEYS.partloadInwards,
    );

    const [inwardDate, setInwardDate] = useState(
        restored?.inwardDate ?? inward?.inward_date ?? defaultDate,
    );
    const [fromStationId, setFromStationId] = useState(
        restored?.fromStationId ??
            inward?.from_station_id ??
            stationOptions[0]?.id ??
            '',
    );
    const [toStationId, setToStationId] = useState(
        restored?.toStationId ??
            inward?.to_station_id ??
            defaultToStationId ??
            stationOptions[1]?.id ??
            '',
    );
    const [challanNumber, setChallanNumber] = useState(
        restored?.challanNumber ?? inward?.challan_number ?? '',
    );
    const [challanDate, setChallanDate] = useState(
        restored?.challanDate ?? inward?.challan_date ?? defaultDate,
    );
    const [vehicleId, setVehicleId] = useState(
        restored?.vehicleId ?? inward?.vehicle_id ?? '',
    );
    const [driverPartyId, setDriverPartyId] = useState(
        restored?.driverPartyId ?? inward?.driver_party_id ?? '',
    );
    const [driverName, setDriverName] = useState(() => {
        if (restored?.driverPartyId) {
            return (
                driverOptions.find(
                    (driver) => driver.id === restored.driverPartyId,
                )?.name ?? ''
            );
        }

        return restored?.driverName ?? inward?.driver_name ?? '';
    });

    const [entries, setEntries] = useState<InwardRegisterLine[]>(() =>
        restored?.entries
            ? mergeCreateFormDraft(
                  (inward?.lines ?? []).length > 0
                      ? (inward?.lines ?? []).map((line) =>
                            mapInwardLineToRow({
                                ...line,
                                clientKey: line.clientKey || newClientKey(),
                            }),
                        )
                      : [
                            {
                                ...emptyEntryDraft(
                                    today,
                                    inward?.from_station_id ??
                                        stationOptions[0]?.id ??
                                        '',
                                    'Paid',
                                ),
                                clientKey: newClientKey(),
                            },
                        ],
                  restored.entries,
              )
            : (inward?.lines ?? []).map((line) =>
                  mapInwardLineToRow({
                      ...line,
                      clientKey: line.clientKey || newClientKey(),
                  }),
              ),
    );

    const [entryDraft, setEntryDraft] = useState<EntryDraft>(() =>
        mergeCreateFormDraft(
            emptyEntryDraft(
                today,
                restored?.fromStationId ??
                    inward?.from_station_id ??
                    stationOptions[0]?.id ??
                    '',
                'Paid',
            ),
            restored?.entryDraft,
        ),
    );
    const [editingKey, setEditingKey] = useState<string | null>(null);
    const [entryErrors, setEntryErrors] = useState<string[]>([]);
    const [formErrors, setFormErrors] = useState<string[]>([]);
    const [editRemark, setEditRemark] = useState('');
    const draft = useCreateFormDraftAutosave({
        enabled: mode === 'create',
        formKey: CREATE_FORM_KEYS.partloadInwards,
        formId: FORM_ID,
        watch: {
            inwardDate,
            fromStationId,
            toStationId,
            challanNumber,
            challanDate,
            vehicleId,
            driverPartyId,
            driverName,
            entries,
            entryDraft,
        },
        getSnapshot: () =>
            ({
                inwardDate,
                fromStationId,
                toStationId,
                challanNumber,
                challanDate,
                vehicleId,
                driverPartyId,
                driverName: driverPartyId === '' ? driverName : '',
                entries,
                entryDraft,
            }) satisfies PartloadInwardCreateDraft,
    });
    const [submitting, setSubmitting] = useState(false);
    const [review, setReview] = useState<PartloadInwardReview | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);

    const goodsComboboxOptions = useMemo(
        (): ComboboxOption[] =>
            goodsTypes.map((item) => ({ id: item.id, label: item.name })),
        [goodsTypes],
    );

    const totals = useMemo(
        () => freightTotals(entries, toStationId),
        [entries, toStationId],
    );

    const patchEntryDraft = useCallback((patch: Partial<EntryDraft>) => {
        setEntryDraft((current) => ({ ...current, ...patch }));
    }, []);

    const resetEntryDraft = useCallback(
        (retain?: Partial<EntryDraft>) => {
            setEntryDraft({
                ...emptyEntryDraft(today, fromStationId, 'Paid'),
                from_station_id: retain?.from_station_id ?? fromStationId,
                agent_party_id: retain?.agent_party_id ?? '',
                basis_of_booking: retain?.basis_of_booking ?? 'Paid',
                ...retain,
                gr_number: '',
                gr_date: today,
                packages: '',
                weight_kg: '',
                freight: '',
                home_delivery_charge: '',
                private_marka: '',
            });
            setEditingKey(null);
            setEntryErrors([]);
        },
        [fromStationId, today],
    );

    const validateEntryDraft = (): string[] => {
        const errors: string[] = [];
        const gr = entryDraft.gr_number.trim();
        if (gr === '') {
            errors.push('G.R. No. is required.');
        }
        if (!entryDraft.gr_date) {
            errors.push('G.R. Date is required.');
        }
        if (!entryDraft.from_station_id) {
            errors.push('From Station is required on the entry.');
        }
        if (!entryDraft.to_station_id) {
            errors.push('To Station is required on the entry.');
        }
        if (!entryDraft.consignor_party_id) {
            errors.push('Consignor is required.');
        }
        if (!entryDraft.consignee_party_id) {
            errors.push('Consignee is required.');
        }
        if (!entryDraft.goods_type_id) {
            errors.push('Goods Name is required.');
        }
        if (!entryDraft.packages || Number(entryDraft.packages) <= 0) {
            errors.push('No. of Pkg. must be greater than zero.');
        }
        if (!entryDraft.weight_kg || Number(entryDraft.weight_kg) <= 0) {
            errors.push('Weight (KG) must be greater than zero.');
        }
        if (
            entryDraft.basis_of_booking !== 'Paid' &&
            entryDraft.basis_of_booking !== 'To Pay'
        ) {
            errors.push('Basis of Booking must be Paid or To Pay.');
        }
        if (entryDraft.freight === '' || Number(entryDraft.freight) < 0) {
            errors.push('Freight is required.');
        }
        if (!entryDraft.agent_party_id) {
            errors.push('Agent is required.');
        }

        if (gr !== '') {
            const duplicate = entries.some((line) => {
                if (editingKey !== null && line.clientKey === editingKey) {
                    return false;
                }

                return line.gr_number.trim().toLowerCase() === gr.toLowerCase();
            });
            if (duplicate) {
                errors.push(`G.R. No. ${gr} is already in the list.`);
            }
        }

        return errors;
    };

    const commitEntry = () => {
        const errors = validateEntryDraft();
        if (errors.length > 0) {
            setEntryErrors(errors);
            return;
        }

        const row: InwardRegisterLine = {
            clientKey: editingKey ?? newClientKey(),
            id: editingKey
                ? entries.find((line) => line.clientKey === editingKey)?.id
                : undefined,
            locked: editingKey
                ? entries.find((line) => line.clientKey === editingKey)?.locked
                : false,
            status_label: editingKey
                ? entries.find((line) => line.clientKey === editingKey)
                      ?.status_label
                : undefined,
            has_delivery_receipt: editingKey
                ? entries.find((line) => line.clientKey === editingKey)
                      ?.has_delivery_receipt
                : undefined,
            ...entryDraft,
            gr_number: entryDraft.gr_number.trim(),
            private_marka: entryDraft.private_marka.trim(),
            home_delivery_charge: entryDraft.home_delivery_charge.trim(),
        };

        setEntries((current) => {
            if (editingKey !== null) {
                return current.map((line) =>
                    line.clientKey === editingKey ? row : line,
                );
            }

            return [...current, row];
        });

        resetEntryDraft({
            from_station_id: entryDraft.from_station_id,
            agent_party_id: entryDraft.agent_party_id,
            basis_of_booking: entryDraft.basis_of_booking,
        });
    };

    const startEditEntry = (line: InwardRegisterLine) => {
        if (lineIsLocked(line)) {
            return;
        }

        setEditingKey(line.clientKey ?? null);
        setEntryDraft({
            gr_number: line.gr_number,
            gr_date: line.gr_date,
            from_station_id: line.from_station_id,
            to_station_id: line.to_station_id,
            consignor_party_id: line.consignor_party_id,
            consignee_party_id: line.consignee_party_id,
            goods_type_id: line.goods_type_id,
            packages: line.packages,
            weight_kg: line.weight_kg,
            basis_of_booking: line.basis_of_booking,
            freight: line.freight,
            home_delivery_charge: line.home_delivery_charge,
            private_marka: line.private_marka,
            agent_party_id: line.agent_party_id,
        });
        setEntryErrors([]);
    };

    const removeEntry = (clientKey: string) => {
        const line = entries.find((item) => item.clientKey === clientKey);
        if (line && lineIsLocked(line)) {
            return;
        }

        setEntries((current) =>
            current.filter((item) => item.clientKey !== clientKey),
        );
        if (editingKey === clientKey) {
            resetEntryDraft();
        }
    };

    const buildReview = (): PartloadInwardReview | null => {
        const headerErrors: string[] = [];
        if (!inwardDate) {
            headerErrors.push('Inward Date is required.');
        }
        if (!fromStationId || !toStationId) {
            headerErrors.push('From and To stations are required.');
        }
        if (fromStationId === toStationId) {
            headerErrors.push('From and To stations must differ.');
        }
        if (!challanNumber.trim()) {
            headerErrors.push('Challan No. is required.');
        }
        if (!challanDate) {
            headerErrors.push('Challan Date is required.');
        }
        if (!vehicleId) {
            headerErrors.push('Truck No. is required.');
        }
        if (!driverName.trim() && !driverPartyId) {
            headerErrors.push('Driver is required.');
        }
        if (entries.length === 0) {
            headerErrors.push('Add at least one G.R. entry.');
        }
        if (mode === 'edit' && editRemark.trim() === '') {
            headerErrors.push('Edit remark is required before saving.');
        }

        if (headerErrors.length > 0) {
            setFormErrors(headerErrors);
            return null;
        }

        setFormErrors([]);

        return {
            inwardNumber: inwardPreview,
            challanNumber: challanNumber.trim(),
            challanDate,
            inwardDate,
            from: stationLabel(fromStationId, stationOptions),
            to: stationLabel(toStationId, stationOptions),
            vehicle:
                vehicleOptions.find((vehicle) => vehicle.id === vehicleId)
                    ?.registration_number ??
                vehicleOptions.find((vehicle) => vehicle.id === vehicleId)
                    ?.label ??
                '—',
            driver: driverName.trim() || '—',
            totalPackages: totals.packages,
            totalDeliveryFreight: totals.delivery,
            totalCrossingFreight: totals.crossing,
            lines: entries.map((line) => ({
                id: line.clientKey ?? line.id ?? newClientKey(),
                grNumber: line.gr_number,
                grDate: line.gr_date,
                to: stationLabel(
                    line.to_station_id,
                    stationOptions,
                    line.to_station_name,
                ),
                disposition: dispositionForLine(
                    line.to_station_id,
                    toStationId,
                ),
                packages: Number(line.packages) || 0,
                freight: Number(line.freight) || 0,
                basis: line.basis_of_booking,
            })),
        };
    };

    const openReview = (event: FormEvent) => {
        event.preventDefault();
        const formElement = document.getElementById(
            FORM_ID,
        ) as HTMLFormElement | null;
        if (formElement && !formElement.reportValidity()) {
            return;
        }

        const nextReview = buildReview();
        if (nextReview === null) {
            return;
        }

        setReview(nextReview);
        setConfirmOpen(true);
    };

    const submitPayloadLines = () =>
        entries.map((line) => ({
            ...(line.id ? { id: line.id } : {}),
            gr_number: line.gr_number.trim(),
            gr_date: line.gr_date,
            from_station_id: line.from_station_id,
            to_station_id: line.to_station_id,
            consignor_party_id: line.consignor_party_id,
            consignee_party_id: line.consignee_party_id,
            goods_type_id: line.goods_type_id,
            packages: line.packages,
            weight_kg: line.weight_kg,
            basis_of_booking: line.basis_of_booking,
            freight: line.freight,
            home_delivery_charge: line.home_delivery_charge || undefined,
            private_marka: line.private_marka || undefined,
            agent_party_id: line.agent_party_id,
        }));

    const submit = () => {
        const body = {
            inward_date: inwardDate,
            from_station_id: fromStationId,
            to_station_id: toStationId,
            challan_number: challanNumber.trim(),
            challan_date: challanDate,
            vehicle_id: vehicleId,
            driver_party_id: driverPartyId || undefined,
            driver_name: driverName.trim() || undefined,
            lines: submitPayloadLines(),
            ...(mode === 'edit' ? { edit_remark: editRemark.trim() } : {}),
        };

        const options = {
            onStart: () => setSubmitting(true),
            onFinish: () => setSubmitting(false),
            onSuccess: () => {
                draft.markSubmittedSuccessfully();
                setConfirmOpen(false);
            },
            onError: (errors: Record<string, string>) => {
                const messages = [...new Set(Object.values(errors))];
                setFormErrors(messages);
            },
        };

        if (mode === 'create' && urls.store) {
            router.post(urls.store, body, options);
            return;
        }

        if (mode === 'edit' && urls.update) {
            router.put(urls.update, body, options);
        }
    };

    const entryToBadge = (lineToStationId: string) =>
        dispositionForLine(lineToStationId, toStationId) === 'delivery' ? (
            <Badge variant="secondary">Delivery</Badge>
        ) : (
            <Badge variant="outline">Forward</Badge>
        );

    return (
        <>
            <form id={FORM_ID} onSubmit={openReview} className="space-y-4 p-4">
                <PartloadBiltyFormSection
                    step={1}
                    title="Inward Details"
                    accent="booking"
                >
                    <div className="grid gap-3 md:grid-cols-3">
                        <div className="space-y-1">
                            <Label htmlFor="inward_number_preview">
                                Inward No.
                            </Label>
                            <Input
                                id="inward_number_preview"
                                value={inwardPreview}
                                readOnly
                                className="bg-muted/40"
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="inward_date" required>
                                Date
                            </Label>
                            <Input
                                id="inward_date"
                                name="inward_date"
                                type="date"
                                required
                                value={inwardDate}
                                onChange={(event) =>
                                    setInwardDate(event.target.value)
                                }
                            />
                        </div>
                        <SearchableStationSelect
                            id="from_station_id"
                            name="from_station_id"
                            label="From Station"
                            options={stationOptions}
                            searchUrl={urls.stations_options}
                            value={fromStationId}
                            onValueChange={setFromStationId}
                            required
                            placeholder="Search from station..."
                        />
                        <SearchableStationSelect
                            id="to_station_id"
                            name="to_station_id"
                            label="To Station"
                            options={stationOptions}
                            searchUrl={urls.stations_options}
                            value={toStationId}
                            onValueChange={setToStationId}
                            required
                            placeholder="Search to station..."
                        />
                        <div className="space-y-1">
                            <Label htmlFor="challan_number" required>
                                Challan No.
                            </Label>
                            <Input
                                id="challan_number"
                                required
                                value={challanNumber}
                                onChange={(event) =>
                                    setChallanNumber(event.target.value)
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="challan_date" required>
                                Challan Date
                            </Label>
                            <Input
                                id="challan_date"
                                type="date"
                                required
                                value={challanDate}
                                onChange={(event) =>
                                    setChallanDate(event.target.value)
                                }
                            />
                        </div>
                        <SearchableVehicleSelect
                            id="vehicle_id"
                            name="vehicle_id"
                            label="Truck No."
                            options={vehicleOptions}
                            searchUrl={urls.vehicles_options}
                            value={vehicleId}
                            onValueChange={(next, option) => {
                                setVehicleId(next);
                                if (
                                    option?.primary_driver_party_id &&
                                    driverPartyId === ''
                                ) {
                                    setDriverPartyId(
                                        option.primary_driver_party_id,
                                    );
                                    setDriverName(
                                        option.primary_driver_name ?? '',
                                    );
                                }
                            }}
                            required
                            partiesOptionsUrl={urls.parties_options}
                            emptyMessage="No vehicles found."
                        />
                        <SearchablePartySelect
                            id="driver_party_id"
                            name="driver_party_id"
                            label="Driver"
                            requiredMark
                            options={driverOptions}
                            searchUrl={urls.parties_options}
                            role="driver"
                            value={driverPartyId}
                            onValueChange={setDriverPartyId}
                            onPartyChange={(party) =>
                                setDriverName(party?.name ?? driverName)
                            }
                        />
                        <div className="space-y-1">
                            <Label htmlFor="driver_name">Driver Name</Label>
                            <Input
                                id="driver_name"
                                value={driverName}
                                onChange={(event) =>
                                    setDriverName(event.target.value)
                                }
                                placeholder="Free-text driver name"
                            />
                        </div>
                    </div>
                </PartloadBiltyFormSection>

                <PartloadBiltyFormSection
                    step={2}
                    title="Bilty Entry"
                    accent="parties"
                    description="Add each external G.R. line to the inward register."
                >
                    <div className="grid gap-3 md:grid-cols-3 lg:grid-cols-4">
                        <div className="space-y-1">
                            <Label htmlFor="entry_gr_number" required>
                                G.R. No.
                            </Label>
                            <Input
                                id="entry_gr_number"
                                value={entryDraft.gr_number}
                                onChange={(event) =>
                                    patchEntryDraft({
                                        gr_number: event.target.value,
                                    })
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="entry_gr_date" required>
                                Date
                            </Label>
                            <Input
                                id="entry_gr_date"
                                type="date"
                                value={entryDraft.gr_date}
                                onChange={(event) =>
                                    patchEntryDraft({
                                        gr_date: event.target.value,
                                    })
                                }
                            />
                        </div>
                        <SearchableStationSelect
                            id="entry_from_station_id"
                            name="entry_from_station_id"
                            label="From Station"
                            requiredMark
                            options={stationOptions}
                            searchUrl={urls.stations_options}
                            value={entryDraft.from_station_id}
                            onValueChange={(value) =>
                                patchEntryDraft({ from_station_id: value })
                            }
                            // Draft row is validated in commitEntry — HTML required
                            // would block Save after a line is already listed.
                            placeholder="From..."
                        />
                        <div className="space-y-1">
                            <SearchableStationSelect
                                id="entry_to_station_id"
                                name="entry_to_station_id"
                                label="To Station"
                                requiredMark
                                options={stationOptions}
                                searchUrl={urls.stations_options}
                                value={entryDraft.to_station_id}
                                onValueChange={(value) =>
                                    patchEntryDraft({ to_station_id: value })
                                }
                                placeholder="To..."
                            />
                            {entryDraft.to_station_id ? (
                                <div>
                                    {entryToBadge(entryDraft.to_station_id)}
                                </div>
                            ) : null}
                        </div>
                        <SearchablePartySelect
                            id="entry_consignor_party_id"
                            name="entry_consignor_party_id"
                            label="Consignor"
                            requiredMark
                            options={partyOptions}
                            searchUrl={urls.parties_options}
                            role="customer"
                            value={entryDraft.consignor_party_id}
                            onValueChange={(value) =>
                                patchEntryDraft({ consignor_party_id: value })
                            }
                        />
                        <SearchablePartySelect
                            id="entry_consignee_party_id"
                            name="entry_consignee_party_id"
                            label="Consignee"
                            requiredMark
                            options={partyOptions}
                            searchUrl={urls.parties_options}
                            role="customer"
                            value={entryDraft.consignee_party_id}
                            onValueChange={(value) =>
                                patchEntryDraft({ consignee_party_id: value })
                            }
                        />
                        <SearchableCombobox
                            id="entry_goods_type_id"
                            name="entry_goods_type_id"
                            label="Goods Name"
                            requiredMark
                            options={goodsComboboxOptions}
                            value={entryDraft.goods_type_id}
                            onValueChange={(value) =>
                                patchEntryDraft({ goods_type_id: value })
                            }
                            placeholder="Search goods..."
                        />
                        <div className="space-y-1">
                            <Label htmlFor="entry_packages" required>
                                No. of Pkg.
                            </Label>
                            <NumericInput
                                id="entry_packages"
                                integer
                                min={0}
                                className="text-right tabular-nums"
                                value={entryDraft.packages}
                                onChange={(value) =>
                                    patchEntryDraft({ packages: value })
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="entry_weight_kg" required>
                                Weight (KG)
                            </Label>
                            <NumericInput
                                id="entry_weight_kg"
                                decimals={3}
                                min={0}
                                className="text-right tabular-nums"
                                value={entryDraft.weight_kg}
                                onChange={(value) =>
                                    patchEntryDraft({ weight_kg: value })
                                }
                            />
                        </div>
                        <SearchableCombobox
                            id="entry_basis_of_booking"
                            name="entry_basis_of_booking"
                            label="Basis of Booking"
                            requiredMark
                            options={BASIS_OPTIONS}
                            value={entryDraft.basis_of_booking}
                            onValueChange={(value) =>
                                patchEntryDraft({
                                    basis_of_booking: value as BasisOfBooking,
                                })
                            }
                            clearable={false}
                        />
                        <div className="space-y-1">
                            <Label htmlFor="entry_freight" required>
                                Freight
                            </Label>
                            <NumericInput
                                id="entry_freight"
                                decimals={2}
                                min={0}
                                className="text-right tabular-nums"
                                value={entryDraft.freight}
                                onChange={(value) =>
                                    patchEntryDraft({ freight: value })
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="entry_hdc">
                                Home Delivery Charge
                            </Label>
                            <NumericInput
                                id="entry_hdc"
                                decimals={2}
                                min={0}
                                className="text-right tabular-nums"
                                value={entryDraft.home_delivery_charge}
                                onChange={(value) =>
                                    patchEntryDraft({
                                        home_delivery_charge: value,
                                    })
                                }
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="entry_private_marka">
                                Private Marka
                            </Label>
                            <Input
                                id="entry_private_marka"
                                value={entryDraft.private_marka}
                                onChange={(event) =>
                                    patchEntryDraft({
                                        private_marka: event.target.value,
                                    })
                                }
                            />
                        </div>
                        <SearchablePartySelect
                            id="entry_agent_party_id"
                            name="entry_agent_party_id"
                            label="Agent"
                            requiredMark
                            options={agentOptions}
                            searchUrl={urls.parties_options}
                            role="transporter"
                            value={entryDraft.agent_party_id}
                            onValueChange={(value) =>
                                patchEntryDraft({ agent_party_id: value })
                            }
                        />
                    </div>
                    {entryErrors.length > 0 ? (
                        <ul className="list-disc space-y-1 pl-5 text-sm text-destructive">
                            {entryErrors.map((error) => (
                                <li key={error}>{error}</li>
                            ))}
                        </ul>
                    ) : null}
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => resetEntryDraft()}
                        >
                            Clear Entry
                        </Button>
                        <Button type="button" onClick={commitEntry}>
                            {editingKey ? 'Update Entry' : 'Add to List'}
                        </Button>
                    </div>
                </PartloadBiltyFormSection>

                <PartloadBiltyFormSection
                    step={3}
                    title="Entries"
                    accent="goods"
                >
                    <div className="overflow-x-auto rounded-md border">
                        <table className="w-full min-w-[1400px] text-left text-sm">
                            <thead className="border-b bg-muted/40 text-muted-foreground">
                                <tr>
                                    <th className="px-2 py-2 font-medium">
                                        S.N.
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        G.R. No.
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Date
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        From
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        To
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Consignor
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Consignee
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Goods
                                    </th>
                                    <th className="px-2 py-2 text-right font-medium">
                                        Pkg.
                                    </th>
                                    <th className="px-2 py-2 text-right font-medium">
                                        Weight (KG)
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Basis
                                    </th>
                                    <th className="px-2 py-2 text-right font-medium">
                                        Freight
                                    </th>
                                    <th className="px-2 py-2 text-right font-medium">
                                        HDC
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Marka
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Agent
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Delivery/Forward
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Edit
                                    </th>
                                    <th className="px-2 py-2 font-medium">
                                        Remove
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {entries.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={18}
                                            className="px-3 py-6 text-center text-muted-foreground"
                                        >
                                            No entries yet. Add a G.R. line
                                            above.
                                        </td>
                                    </tr>
                                ) : (
                                    entries.map((line, index) => {
                                        const locked = lineIsLocked(line);
                                        return (
                                            <tr
                                                key={line.clientKey}
                                                className="border-b last:border-0"
                                            >
                                                <td className="px-2 py-2 tabular-nums">
                                                    {index + 1}
                                                </td>
                                                <td className="px-2 py-2 font-medium">
                                                    {line.gr_number}
                                                    {locked ? (
                                                        <Badge
                                                            variant="outline"
                                                            className="ml-1"
                                                        >
                                                            {line.status_label ??
                                                                'Locked'}
                                                        </Badge>
                                                    ) : null}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {line.gr_date}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {stationLabel(
                                                        line.from_station_id,
                                                        stationOptions,
                                                        line.from_station_name,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {stationLabel(
                                                        line.to_station_id,
                                                        stationOptions,
                                                        line.to_station_name,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {partyLabel(
                                                        line.consignor_party_id,
                                                        partyOptions,
                                                        line.consignor_name,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {partyLabel(
                                                        line.consignee_party_id,
                                                        partyOptions,
                                                        line.consignee_name,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {goodsLabel(
                                                        line.goods_type_id,
                                                        goodsTypes,
                                                        line.goods_name,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2 text-right tabular-nums">
                                                    {formatQuantity(
                                                        line.packages,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2 text-right tabular-nums">
                                                    {formatWeightKg(
                                                        line.weight_kg,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {line.basis_of_booking}
                                                </td>
                                                <td className="px-2 py-2 text-right tabular-nums">
                                                    {formatInr(line.freight)}
                                                </td>
                                                <td className="px-2 py-2 text-right tabular-nums">
                                                    {formatInr(
                                                        line.home_delivery_charge ||
                                                            0,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {line.private_marka || '—'}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {partyLabel(
                                                        line.agent_party_id,
                                                        agentOptions,
                                                        line.agent_name,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2">
                                                    {entryToBadge(
                                                        line.to_station_id,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2">
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={locked}
                                                        onClick={() =>
                                                            startEditEntry(line)
                                                        }
                                                    >
                                                        <Pencil className="size-3.5" />
                                                    </Button>
                                                </td>
                                                <td className="px-2 py-2">
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={locked}
                                                        onClick={() => {
                                                            if (
                                                                !line.clientKey
                                                            ) {
                                                                return;
                                                            }

                                                            removeEntry(
                                                                line.clientKey,
                                                            );
                                                        }}
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </Button>
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>
                </PartloadBiltyFormSection>

                <div className="grid gap-3 sm:grid-cols-3">
                    <div className="rounded-md border bg-muted/30 px-3 py-2">
                        <div className="text-xs text-muted-foreground">
                            Total Packages
                        </div>
                        <div className="font-medium tabular-nums">
                            {formatQuantity(totals.packages)}
                        </div>
                    </div>
                    <div className="rounded-md border bg-muted/30 px-3 py-2">
                        <div className="text-xs text-muted-foreground">
                            Total Delivery Freight
                        </div>
                        <div className="font-medium tabular-nums">
                            {formatInr(totals.delivery)}
                        </div>
                    </div>
                    <div className="rounded-md border bg-muted/30 px-3 py-2">
                        <div className="text-xs text-muted-foreground">
                            Total Crossing Freight
                        </div>
                        <div className="font-medium tabular-nums">
                            {formatInr(totals.crossing)}
                        </div>
                    </div>
                </div>

                {mode === 'edit' ? (
                    <div className="space-y-1">
                        <Label htmlFor="edit_remark" required>
                            Edit Remark
                        </Label>
                        <Input
                            id="edit_remark"
                            value={editRemark}
                            onChange={(event) =>
                                setEditRemark(event.target.value)
                            }
                            placeholder="Reason for editing this inward register"
                            required
                        />
                    </div>
                ) : null}

                {formErrors.length > 0 ? (
                    <ul className="list-disc space-y-1 pl-5 text-sm text-destructive">
                        {formErrors.map((error) => (
                            <li key={error}>{error}</li>
                        ))}
                    </ul>
                ) : null}

                <PartloadBiltyFormActions>
                    <CreateFormDraftClearButton
                        enabled={mode === 'create'}
                        disabled={submitting}
                        onClear={draft.clearDraftAndReload}
                    />
                    <Button asChild type="button" variant="outline">
                        <Link href={urls.index}>Cancel</Link>
                    </Button>
                    <Button
                        type="submit"
                        disabled={submitting}
                        className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                    >
                        {mode === 'create' ? 'Save' : 'Save Changes'}
                    </Button>
                </PartloadBiltyFormActions>
            </form>

            <PartloadInwardConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                review={review}
                processing={submitting}
                errors={formErrors}
                onConfirm={submit}
            />
        </>
    );
}
