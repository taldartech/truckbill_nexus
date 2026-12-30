import { Head, Link, router, usePage } from '@inertiajs/react';
import { Plus, Printer } from 'lucide-react';
import { Fragment, useCallback, useMemo, useRef, useState } from 'react';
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
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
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
import { Label } from '@/components/ui/label';
import { formatQuantity, formatWeightKg } from '@/lib/display-format';
import {
    PartloadBiltyFormActions,
    PartloadBiltyFormSection,
} from '@/pages/partload/bilties/partload-bilty-form-sections';

const ADD_FOR_ALL = '__all__';
const DRIVER_CUSTOM_PREFIX = 'custom:';
const FORM_ID = 'partload-loading-report-form';

type StationOption = StationSelectOption;
type VehicleOption = VehicleSelectOption & {
    label?: string;
    registration_number?: string;
};
type DriverOption = {
    id: string;
    name: string;
    city?: string | null;
    state?: string | null;
};

type EligibleRow = {
    id: string;
    lorry_receipt_id: string;
    partload_inward_line_id?: string;
    lr_number: string;
    lr_date: string | null;
    from_station_id?: string | null;
    from_station_name: string | null;
    to_station_id?: string | null;
    to_station_name: string | null;
    consignee_name: string | null;
    goods_name: string;
    packages: string;
    weight_kg: string;
    private_marka?: string | null;
};

type Props = {
    stations: StationOption[];
    trucks: VehicleOption[];
    drivers: DriverOption[];
    bilties: EligibleRow[];
    inwardDetails: EligibleRow[];
    defaultDate: string;
    defaults?: {
        from_station_id?: string;
        to_station_id?: string;
    };
    errors?: Record<string, string>;
    urls: {
        print: string;
        pending_loading: string;
        vehicles_options?: string;
        parties_options?: string;
    };
};

type PoolRow = EligibleRow & {
    optionKey: string;
    lineType: 'Booking' | 'Crossing';
};

type DetailLine = {
    lineId: string;
    optionKey: string;
    privateMarka: string;
};

type LoadingReportCreateDraft = {
    fromStationId: string;
    toStationId: string;
    vehicleId: string;
    driverValue: string;
    date: string;
    remark: string;
    lines: DetailLine[];
};

function queryParamFromUrl(pageUrl: string, name: string): string {
    const queryStart = pageUrl.indexOf('?');

    if (queryStart === -1) {
        return '';
    }

    return new URLSearchParams(pageUrl.slice(queryStart + 1)).get(name) ?? '';
}

function newLineId(): string {
    return `line-${crypto.randomUUID()}`;
}

function emptyLine(): DetailLine {
    return { lineId: newLineId(), optionKey: '', privateMarka: '' };
}

function isDriverCustomValue(value: string): boolean {
    return value.startsWith(DRIVER_CUSTOM_PREFIX);
}

function driverDisplayName(
    drivers: DriverOption[],
    driverValue: string,
): string {
    if (driverValue === '') {
        return '';
    }

    if (isDriverCustomValue(driverValue)) {
        return driverValue.slice(DRIVER_CUSTOM_PREFIX.length).trim();
    }

    return drivers.find((driver) => driver.id === driverValue)?.name ?? '';
}

export default function PartloadLoadingReportCreate({
    stations,
    trucks,
    drivers,
    bilties,
    inwardDetails,
    defaultDate,
    defaults,
    errors = {},
    urls,
}: Props) {
    const { url: pageUrl } = usePage();
    const queryFrom =
        defaults?.from_station_id ||
        queryParamFromUrl(pageUrl, 'from_station_id');
    const queryTo =
        defaults?.to_station_id || queryParamFromUrl(pageUrl, 'to_station_id');
    const restored = useRestoredCreateFormDraft<LoadingReportCreateDraft>(
        true,
        CREATE_FORM_KEYS.partloadLoadingReports,
        `${queryFrom}:${queryTo}`,
    );

    const [fromStationId, setFromStationId] = useState(
        () => restored?.fromStationId ?? queryFrom,
    );
    const [toStationId, setToStationId] = useState(
        () => restored?.toStationId ?? queryTo,
    );
    const [vehicleId, setVehicleId] = useState(restored?.vehicleId ?? '');
    const [driverValue, setDriverValue] = useState(restored?.driverValue ?? '');
    const [date, setDate] = useState(restored?.date ?? defaultDate);
    const [remark, setRemark] = useState(restored?.remark ?? '');
    const [addForStationId, setAddForStationId] = useState('');
    const [addForMessage, setAddForMessage] = useState<string | null>(null);
    const [lines, setLines] = useState<DetailLine[]>(() =>
        restored?.lines
            ? mergeCreateFormDraft([emptyLine()], restored.lines)
            : [emptyLine()],
    );
    const draft = useCreateFormDraftAutosave({
        enabled: true,
        formKey: CREATE_FORM_KEYS.partloadLoadingReports,
        contextId: `${queryFrom}:${queryTo}`,
        formId: FORM_ID,
        watch: {
            fromStationId,
            toStationId,
            vehicleId,
            driverValue,
            date,
            remark,
            lines,
        },
        getSnapshot: () =>
            ({
                fromStationId,
                toStationId,
                vehicleId,
                driverValue,
                date,
                remark,
                lines,
            }) satisfies LoadingReportCreateDraft,
    });
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [addLineConfirmOpen, setAddLineConfirmOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [clientError, setClientError] = useState<string | null>(null);
    const submitAllowed = useRef(false);
    const skipAddLinePromptRef = useRef(false);

    const poolRows: PoolRow[] = useMemo(
        () => [
            ...bilties.map((row): PoolRow => ({
                optionKey: `lr:${row.id}`,
                lineType: 'Booking',
                ...row,
            })),
            ...inwardDetails.map((row): PoolRow => ({
                optionKey: `inward:${row.id}`,
                lineType: 'Crossing',
                ...row,
            })),
        ],
        [bilties, inwardDetails],
    );

    const poolByKey = useMemo(() => {
        const map = new Map<string, PoolRow>();

        for (const row of poolRows) {
            map.set(row.optionKey, row);
        }

        return map;
    }, [poolRows]);

    const destinationStations = useMemo(() => {
        const byId = new Map<string, StationOption>();

        for (const station of stations) {
            byId.set(station.id, station);
        }

        for (const row of poolRows) {
            if (row.to_station_id && !byId.has(row.to_station_id)) {
                byId.set(row.to_station_id, {
                    id: row.to_station_id,
                    name: row.to_station_name ?? 'Station',
                });
            }
        }

        return [...byId.values()].sort((a, b) =>
            (a.name ?? '').localeCompare(b.name ?? ''),
        );
    }, [poolRows, stations]);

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

    const emptyLines = useMemo(
        () => lines.filter((line) => line.optionKey === ''),
        [lines],
    );

    type StationGroup = {
        key: string;
        stationName: string | null;
        packages: number;
        weightKg: number;
        rows: Array<{ line: DetailLine; index: number; row?: PoolRow }>;
    };

    const stationGroups = useMemo((): StationGroup[] => {
        const groups = new Map<string, StationGroup>();
        const order: string[] = [];

        filledLines.forEach((line) => {
            const row = poolByKey.get(line.optionKey);
            const stationId = row?.to_station_id ?? '';
            const key = stationId === '' ? '__none__' : stationId;
            const index = lines.findIndex(
                (candidate) => candidate.lineId === line.lineId,
            );

            if (!groups.has(key)) {
                order.push(key);
                groups.set(key, {
                    key,
                    stationName: row?.to_station_name ?? null,
                    packages: 0,
                    weightKg: 0,
                    rows: [],
                });
            }

            const group = groups.get(key)!;
            group.packages += Number(row?.packages) || 0;
            group.weightKg += Number(row?.weight_kg) || 0;
            group.rows.push({ line, index, row });
        });

        return order.map((key) => groups.get(key)!);
    }, [filledLines, lines, poolByKey]);

    const totals = useMemo(() => {
        let packages = 0;
        let weightKg = 0;

        for (const line of filledLines) {
            const row = poolByKey.get(line.optionKey);

            if (row === undefined) {
                continue;
            }

            packages += Number(row.packages) || 0;
            weightKg += Number(row.weight_kg) || 0;
        }

        return { packages, weightKg };
    }, [filledLines, poolByKey]);

    const driverComboboxOptions: ComboboxOption[] = useMemo(
        () =>
            drivers.map((driver) => {
                const parts = [driver.name];

                if (driver.city) {
                    parts.push(driver.city);
                }

                return { id: driver.id, label: parts.join(' · ') };
            }),
        [drivers],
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
                    label: row.lr_number,
                    description: `${row.lineType} · ${row.to_station_name ?? '—'} · ${row.consignee_name ?? '—'}`,
                })),
        [poolRows, usedOptionKeys],
    );

    const unusedPoolRows = useMemo(
        () => poolRows.filter((row) => !usedOptionKeys.has(row.optionKey)),
        [poolRows, usedOptionKeys],
    );

    const setLineOptionKey = (lineId: string, optionKey: string) => {
        const marka =
            optionKey === ''
                ? ''
                : (poolByKey.get(optionKey)?.private_marka ?? '');

        setLines((current) =>
            current.map((line) =>
                line.lineId === lineId
                    ? { ...line, optionKey, privateMarka: marka }
                    : line,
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

    const setLineMarka = (lineId: string, privateMarka: string) => {
        setLines((current) =>
            current.map((line) =>
                line.lineId === lineId ? { ...line, privateMarka } : line,
            ),
        );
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
                    privateMarka: poolByKey.get(optionKey)?.private_marka ?? '',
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
                    ? 'No pending bilties or inward entries remain to add.'
                    : 'No pending bilties or inward entries found for this station.',
            );
            setAddForStationId('');

            return;
        }

        const addedCount = matching.filter(
            (row) => !usedOptionKeys.has(row.optionKey),
        ).length;
        appendLinesForKeys(matching.map((row) => row.optionKey));

        setAddForMessage(
            `Added ${addedCount} line${addedCount === 1 ? '' : 's'}.`,
        );
        setAddForStationId('');
    };

    const resolveDriverPayload = (): {
        driver_party_id: string | null;
        driver_name: string;
    } | null => {
        const name = driverDisplayName(drivers, driverValue).trim();

        if (name === '') {
            return null;
        }

        if (isDriverCustomValue(driverValue)) {
            return { driver_party_id: null, driver_name: name };
        }

        if (driverValue !== '') {
            return { driver_party_id: driverValue, driver_name: name };
        }

        return null;
    };

    const buildDetails = () =>
        filledLines.map((line) => {
            const row = poolByKey.get(line.optionKey);

            return {
                lorry_receipt_id: row?.lorry_receipt_id ?? '',
                partload_inward_line_id: row?.partload_inward_line_id ?? null,
                private_marka: line.privateMarka.trim() || null,
            };
        });

    const postPrint = () => {
        const driver = resolveDriverPayload();

        if (driver === null) {
            return;
        }

        setSubmitting(true);
        router.post(
            urls.print,
            {
                from_station_id: fromStationId,
                to_station_id: toStationId,
                vehicle_id: vehicleId,
                driver_party_id: driver.driver_party_id,
                driver_name: driver.driver_name,
                date,
                remark: remark.trim() || null,
                details: buildDetails(),
            },
            {
                onFinish: () => {
                    submitAllowed.current = false;
                    setSubmitting(false);
                },
                onSuccess: () => {
                    draft.markSubmittedSuccessfully();
                    setConfirmOpen(false);
                },
            },
        );
    };

    const openConfirm = (event: React.FormEvent) => {
        event.preventDefault();

        if (submitAllowed.current) {
            return;
        }

        setClientError(null);

        const form = document.getElementById(FORM_ID) as HTMLFormElement | null;

        if (form && !form.reportValidity()) {
            return;
        }

        if (resolveDriverPayload() === null) {
            setClientError(
                'Select a driver from the list or enter a driver name.',
            );

            return;
        }

        if (filledLines.length === 0) {
            setClientError('Add at least one GR / Bilty line before printing.');

            return;
        }

        setConfirmOpen(true);
    };

    const stationName = (id: string) =>
        stations.find((station) => station.id === id)?.name ?? '—';
    const truckLabel =
        trucks.find((truck) => truck.id === vehicleId)?.registration_number ??
        trucks.find((truck) => truck.id === vehicleId)?.label ??
        '—';

    return (
        <>
            <Head title="Generate Loading Report" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Generate Loading Report"
                    backHref={urls.pending_loading}
                    backLabel="Pending Loading"
                >
                    <form
                        id={FORM_ID}
                        onSubmit={openConfirm}
                        className="space-y-4 p-4"
                        noValidate={false}
                    >
                        <PartloadBiltyFormSection
                            step={1}
                            title="Route & Vehicle"
                            accent="booking"
                            headRight={
                                <div className="space-y-1">
                                    <Label htmlFor="date" required>
                                        Report Date
                                    </Label>
                                    <Input
                                        id="date"
                                        name="date"
                                        type="date"
                                        className="h-9 w-40"
                                        value={date}
                                        onChange={(e) =>
                                            setDate(e.target.value)
                                        }
                                        required
                                    />
                                </div>
                            }
                        >
                            <div className="grid gap-3 lg:grid-cols-4">
                                <SearchableStationSelect
                                    id="from_station_id"
                                    name="from_station_id"
                                    label="From Station"
                                    options={stations}
                                    value={fromStationId}
                                    onValueChange={(value) =>
                                        setFromStationId(value)
                                    }
                                    required
                                    error={errors.from_station_id}
                                />
                                <SearchableStationSelect
                                    id="to_station_id"
                                    name="to_station_id"
                                    label="To Station"
                                    options={stations}
                                    value={toStationId}
                                    onValueChange={(value) =>
                                        setToStationId(value)
                                    }
                                    required
                                    error={errors.to_station_id}
                                />
                                <SearchableVehicleSelect
                                    id="vehicle_id"
                                    name="vehicle_id"
                                    label="Truck No."
                                    options={trucks}
                                    value={vehicleId}
                                    onValueChange={(value) =>
                                        setVehicleId(value)
                                    }
                                    searchUrl={urls.vehicles_options}
                                    required
                                    error={errors.vehicle_id}
                                />
                                <SearchableCombobox
                                    id="driver_control"
                                    name="driver_name_display"
                                    label="Driver"
                                    options={driverComboboxOptions}
                                    value={driverValue}
                                    onValueChange={(value) =>
                                        setDriverValue(value)
                                    }
                                    allowCustomValue
                                    required
                                    placeholder="Search driver or type name…"
                                    emptyMessage="No drivers found. Type a name to use free text."
                                    error={
                                        errors.driver_name ??
                                        errors.driver_party_id
                                    }
                                />
                            </div>
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={2}
                            title="Bilty Details"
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
                                        placeholder="Search and select destination station..."
                                    />
                                    {addForMessage ? (
                                        <p className="text-xs text-muted-foreground">
                                            {addForMessage}
                                        </p>
                                    ) : (
                                        <p className="text-xs text-muted-foreground">
                                            Add all eligible unused lines for a
                                            destination, or pick GRs per line
                                            below.
                                        </p>
                                    )}
                                </div>
                            }
                        >
                            {errors.details ? (
                                <p className="text-sm text-destructive">
                                    {errors.details}
                                </p>
                            ) : null}

                            <div className="-mx-3 -mb-3 overflow-x-auto border-t sm:-mx-4">
                                <table className="w-full min-w-[920px] text-left text-sm">
                                    <thead className="border-b bg-muted/40 text-muted-foreground">
                                        <tr>
                                            <th className="w-12 px-3 py-2 font-medium">
                                                S.N.
                                            </th>
                                            <th className="min-w-[10rem] px-3 py-2 font-medium">
                                                GR/Bilty No.
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Pvt. Marka
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                No. of Units/Pkg
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Goods Name
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                To Station
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Consignee Name
                                            </th>
                                            <th className="px-3 py-2 font-medium">
                                                Weight (KG)
                                            </th>
                                            <th className="w-20 px-3 py-2 font-medium">
                                                Action
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {(() => {
                                            let serial = 0;

                                            return stationGroups.map(
                                                (group) => (
                                                    <Fragment key={group.key}>
                                                        {group.stationName ? (
                                                            <tr className="border-b bg-muted/30">
                                                                <td
                                                                    colSpan={3}
                                                                    className="px-3 py-2 text-xs font-semibold tracking-wide uppercase"
                                                                >
                                                                    {
                                                                        group.stationName
                                                                    }
                                                                    <span className="ms-2 font-normal text-muted-foreground normal-case">
                                                                        (
                                                                        {
                                                                            group
                                                                                .rows
                                                                                .length
                                                                        }
                                                                        )
                                                                    </span>
                                                                </td>
                                                                <td className="px-3 py-2 font-semibold tabular-nums">
                                                                    {formatQuantity(
                                                                        String(
                                                                            group.packages,
                                                                        ),
                                                                    )}
                                                                </td>
                                                                <td
                                                                    colSpan={3}
                                                                />
                                                                <td className="px-3 py-2 font-semibold tabular-nums">
                                                                    {formatWeightKg(
                                                                        group.weightKg,
                                                                    )}
                                                                </td>
                                                                <td />
                                                            </tr>
                                                        ) : null}
                                                        {group.rows.map(
                                                            ({
                                                                line,
                                                                index,
                                                                row,
                                                            }) => {
                                                                serial += 1;

                                                                return (
                                                                    <tr
                                                                        key={
                                                                            line.lineId
                                                                        }
                                                                        className="border-b last:border-0"
                                                                    >
                                                                        <td className="px-3 py-2 text-muted-foreground tabular-nums">
                                                                            {
                                                                                serial
                                                                            }
                                                                        </td>
                                                                        <td className="px-3 py-2">
                                                                            <span className="font-medium">
                                                                                {row?.lr_number ??
                                                                                    '—'}
                                                                            </span>
                                                                            <div className="text-xs text-muted-foreground">
                                                                                {row?.lineType ??
                                                                                    ''}
                                                                            </div>
                                                                        </td>
                                                                        <td className="px-3 py-2">
                                                                            <Input
                                                                                className="h-9 min-w-[5rem]"
                                                                                value={
                                                                                    line.privateMarka
                                                                                }
                                                                                onChange={(
                                                                                    e,
                                                                                ) =>
                                                                                    setLineMarka(
                                                                                        line.lineId,
                                                                                        e
                                                                                            .target
                                                                                            .value,
                                                                                    )
                                                                                }
                                                                                placeholder="—"
                                                                                aria-label={`Private marka line ${index + 1}`}
                                                                            />
                                                                        </td>
                                                                        <td className="px-3 py-2 tabular-nums">
                                                                            {row
                                                                                ? formatQuantity(
                                                                                      row.packages,
                                                                                  )
                                                                                : '—'}
                                                                        </td>
                                                                        <td className="px-3 py-2">
                                                                            {row?.goods_name ??
                                                                                '—'}
                                                                        </td>
                                                                        <td className="px-3 py-2">
                                                                            {row?.to_station_name ??
                                                                                '—'}
                                                                        </td>
                                                                        <td className="px-3 py-2">
                                                                            {row?.consignee_name ??
                                                                                '—'}
                                                                        </td>
                                                                        <td className="px-3 py-2 tabular-nums">
                                                                            {row
                                                                                ? formatWeightKg(
                                                                                      row.weight_kg,
                                                                                  )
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
                                                            },
                                                        )}
                                                    </Fragment>
                                                ),
                                            );
                                        })()}
                                        {emptyLines.map((line, emptyIndex) => {
                                            const index = lines.findIndex(
                                                (candidate) =>
                                                    candidate.lineId ===
                                                    line.lineId,
                                            );

                                            return (
                                                <tr
                                                    key={line.lineId}
                                                    className="border-b last:border-0"
                                                >
                                                    <td className="px-3 py-2 text-muted-foreground tabular-nums">
                                                        {filledLines.length +
                                                            emptyIndex +
                                                            1}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <SearchableCombobox
                                                            id={`gr_${line.lineId}`}
                                                            name={`gr_${line.lineId}`}
                                                            label="GR / Bilty"
                                                            className="space-y-0 [&_[data-searchable-combobox-label-row]]:sr-only"
                                                            options={optionsForLine(
                                                                line.optionKey,
                                                            )}
                                                            value={
                                                                line.optionKey
                                                            }
                                                            onValueChange={(
                                                                key,
                                                            ) => {
                                                                if (key) {
                                                                    setLineOptionKey(
                                                                        line.lineId,
                                                                        key,
                                                                    );
                                                                }
                                                            }}
                                                            placeholder="Search GR…"
                                                            emptyMessage="No eligible GR available."
                                                        />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <Input
                                                            className="h-9 min-w-[5rem]"
                                                            value={
                                                                line.privateMarka
                                                            }
                                                            onChange={(e) =>
                                                                setLineMarka(
                                                                    line.lineId,
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            placeholder="—"
                                                            aria-label={`Private marka line ${index + 1}`}
                                                        />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        —
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        —
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        —
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        —
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        —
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
                                                    colSpan={9}
                                                    className="px-3 py-6 text-center text-muted-foreground"
                                                >
                                                    No pending bilties or
                                                    forward inward lines
                                                    available.
                                                </td>
                                            </tr>
                                        ) : null}
                                    </tbody>
                                </table>
                            </div>

                            <div className="flex justify-end pt-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={addEmptyLine}
                                    disabled={poolRows.length === 0}
                                >
                                    <Plus className="size-3.5" aria-hidden />
                                    Add Line
                                </Button>
                            </div>
                        </PartloadBiltyFormSection>

                        <PartloadBiltyFormSection
                            step={3}
                            title="Summary"
                            accent="charges"
                        >
                            <dl className="grid gap-3 sm:grid-cols-2">
                                <div className="flex justify-between gap-2 rounded-md border bg-muted/15 px-3 py-2 text-sm">
                                    <dt className="text-muted-foreground">
                                        Packages
                                    </dt>
                                    <dd className="font-semibold tabular-nums">
                                        {formatQuantity(
                                            String(totals.packages),
                                        )}
                                    </dd>
                                </div>
                                <div className="flex justify-between gap-2 rounded-md border bg-muted/15 px-3 py-2 text-sm">
                                    <dt className="text-muted-foreground">
                                        Total Weight (KG)
                                    </dt>
                                    <dd className="font-semibold tabular-nums">
                                        {formatWeightKg(totals.weightKg)}
                                    </dd>
                                </div>
                            </dl>
                            <div className="space-y-1">
                                <Label htmlFor="remark">Remarks</Label>
                                <Input
                                    id="remark"
                                    value={remark}
                                    onChange={(e) => setRemark(e.target.value)}
                                />
                            </div>
                            {clientError ? (
                                <p className="text-sm text-destructive">
                                    {clientError}
                                </p>
                            ) : null}
                            <PartloadBiltyFormActions>
                                <CreateFormDraftClearButton
                                    enabled
                                    disabled={submitting}
                                    onClear={draft.clearDraftAndReload}
                                />
                                <Button asChild variant="outline">
                                    <Link href={urls.pending_loading}>
                                        Cancel
                                    </Link>
                                </Button>
                                <Button
                                    type="submit"
                                    className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                    disabled={
                                        submitting || filledLines.length === 0
                                    }
                                >
                                    <Printer className="size-4" aria-hidden />
                                    Print
                                </Button>
                            </PartloadBiltyFormActions>
                        </PartloadBiltyFormSection>
                    </form>
                </AppIndexListCard>
            </AppIndexPage>

            <ConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                tone="create"
                size="medium"
                title="Print loading report?"
                description="Review route, vehicle, and loaded lines before opening the print view."
                confirmLabel="Print Loading Report"
                processing={submitting}
                onConfirm={() => {
                    submitAllowed.current = true;
                    postPrint();
                }}
            >
                <dl className="grid gap-2 text-sm sm:grid-cols-2">
                    <div>
                        <dt className="text-muted-foreground">Date</dt>
                        <dd className="font-medium">{date}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Truck</dt>
                        <dd className="font-medium">{truckLabel}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Driver</dt>
                        <dd className="font-medium">
                            {driverDisplayName(drivers, driverValue) || '—'}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Route</dt>
                        <dd className="font-medium">
                            {stationName(fromStationId)} →{' '}
                            {stationName(toStationId)}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Lines</dt>
                        <dd className="font-medium">{filledLines.length}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Totals</dt>
                        <dd className="font-medium">
                            {formatQuantity(String(totals.packages))} pkgs ·{' '}
                            {formatQuantity(String(totals.weightKg))} KG
                        </dd>
                    </div>
                    {remark.trim() ? (
                        <div className="sm:col-span-2">
                            <dt className="text-muted-foreground">Remarks</dt>
                            <dd className="font-medium">{remark.trim()}</dd>
                        </div>
                    ) : null}
                </dl>
            </ConfirmationDialog>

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
