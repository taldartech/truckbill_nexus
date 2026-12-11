import { Head, Link, router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useMemo, useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import {
    PartloadInwardConfirmationDialog,
    type PartloadInwardReview,
} from '@/components/partload/partload-inward-confirmation-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NumericInput } from '@/components/numeric-input';
import { Label } from '@/components/ui/label';
import { formatKgAsMt, formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';

type ChallanLine = {
    lorry_receipt_id: string;
    lr_number: string | null;
    gr_date?: string | null;
    consignor_name: string | null;
    consignee_name: string | null;
    goods_name?: string | null;
    basis_of_booking?: string | null;
    freight?: string | null;
    agent_name?: string | null;
    private_marka?: string | null;
    to_station_id: string | null;
    to_station_name: string | null;
    packages: string;
    weight_kg: string;
    default_disposition: 'delivery' | 'forward';
};

type EligibleChallan = {
    id: string;
    challan_number: string;
    challan_date: string | null;
    from_station_name: string | null;
    to_station_id: string | null;
    to_station_name: string | null;
    vehicle_registration: string | null;
    driver_name: string | null;
    lines: ChallanLine[];
};

type ManualBilty = {
    id: string;
    lr_number: string | null;
    gr_date?: string | null;
    consignor_name: string | null;
    consignee_name: string | null;
    goods_name?: string | null;
    basis_of_booking?: string | null;
    freight?: string | null;
    agent_name?: string | null;
    private_marka?: string | null;
    from_station_name: string | null;
    to_station_id: string | null;
    to_station_name: string | null;
    packages: string;
    weight_kg: string;
    default_disposition: 'delivery' | 'forward';
};

type StationOption = { id: string; name: string };

type Props = {
    preselectedChallanId: string | null;
    entryMode?: 'electronic' | 'manual';
    eligibleChallans: EligibleChallan[];
    stationOptions?: StationOption[];
    manualEligibleBilties?: ManualBilty[];
    urls: {
        index: string;
        store: string;
        in_transit: string;
        create_electronic?: string;
        create_manual?: string;
    };
};

function ReceiptTotals({
    totals,
}: {
    totals: { packages: number; delivery: number; crossing: number };
}) {
    return (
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
    );
}

type LineFormState = {
    lorry_receipt_id: string;
    disposition: 'delivery' | 'forward';
    packages: string;
    weight_kg: string;
    is_damaged: boolean;
    remark: string;
};

export default function PartloadInwardsCreate({
    preselectedChallanId,
    entryMode = 'electronic',
    eligibleChallans,
    stationOptions = [],
    manualEligibleBilties = [],
    urls,
}: Props) {
    const [mode, setMode] = useState<'electronic' | 'manual'>(entryMode);
    const initialChallanId =
        preselectedChallanId &&
        eligibleChallans.some((c) => c.id === preselectedChallanId)
            ? preselectedChallanId
            : (eligibleChallans[0]?.id ?? '');

    const [challanId, setChallanId] = useState(initialChallanId);
    const [typedChallanNumber, setTypedChallanNumber] = useState('');
    const [typedChallanDate, setTypedChallanDate] = useState(
        new Date().toISOString().slice(0, 10),
    );
    const [fromStationId, setFromStationId] = useState(
        stationOptions[0]?.id ?? '',
    );
    const [toStationId, setToStationId] = useState(
        stationOptions[1]?.id ?? stationOptions[0]?.id ?? '',
    );
    const [driverName, setDriverName] = useState('');
    const [selectedManualIds, setSelectedManualIds] = useState<string[]>([]);

    useEffect(() => {
        if (
            preselectedChallanId &&
            eligibleChallans.some((c) => c.id === preselectedChallanId)
        ) {
            setChallanId(preselectedChallanId);
        }
    }, [preselectedChallanId, eligibleChallans]);
    const [inwardDate, setInwardDate] = useState(
        new Date().toISOString().slice(0, 10),
    );
    const [remark, setRemark] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [review, setReview] = useState<PartloadInwardReview | null>(null);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [confirmErrors, setConfirmErrors] = useState<string[]>([]);

    const activeChallan = useMemo(
        () => eligibleChallans.find((c) => c.id === challanId) ?? null,
        [challanId, eligibleChallans],
    );

    const [lineStates, setLineStates] = useState<Record<string, LineFormState>>(
        {},
    );

    useEffect(() => {
        if (!activeChallan) {
            setLineStates({});
            return;
        }
        const next: Record<string, LineFormState> = {};
        for (const line of activeChallan.lines) {
            next[line.lorry_receipt_id] = {
                lorry_receipt_id: line.lorry_receipt_id,
                disposition: line.default_disposition,
                packages: String(Math.round(Number(line.packages) || 0)),
                weight_kg: line.weight_kg,
                is_damaged: false,
                remark: '',
            };
        }
        setLineStates(next);
    }, [activeChallan]);

    const updateLine = (lrId: string, patch: Partial<LineFormState>) => {
        setLineStates((prev) => ({
            ...prev,
            [lrId]: { ...prev[lrId], ...patch },
        }));
    };

    const lineState = (line: ChallanLine): LineFormState =>
        lineStates[line.lorry_receipt_id] ?? {
            lorry_receipt_id: line.lorry_receipt_id,
            disposition: line.default_disposition,
            packages: line.packages,
            weight_kg: line.weight_kg,
            is_damaged: false,
            remark: '',
        };

    const selectedManualBilties = useMemo(
        () =>
            manualEligibleBilties.filter((bilty) =>
                selectedManualIds.includes(bilty.id),
            ),
        [manualEligibleBilties, selectedManualIds],
    );

    const allManualSelected =
        manualEligibleBilties.length > 0 &&
        selectedManualIds.length === manualEligibleBilties.length;

    const selectAllManual = () => {
        setSelectedManualIds(manualEligibleBilties.map((bilty) => bilty.id));
        setLineStates((prev) => {
            const next = { ...prev };
            for (const bilty of manualEligibleBilties) {
                next[bilty.id] = next[bilty.id] ?? {
                    lorry_receipt_id: bilty.id,
                    disposition: bilty.default_disposition,
                    packages: String(Math.round(Number(bilty.packages) || 0)),
                    weight_kg: bilty.weight_kg,
                    is_damaged: false,
                    remark: '',
                };
            }
            return next;
        });
    };

    const receiptTotals = (
        rows: Array<{
            id: string;
            freight?: string | null;
            defaultDisposition: 'delivery' | 'forward';
            packages: string;
        }>,
    ) =>
        rows.reduce(
            (sum, row) => {
                const state = lineStates[row.id];
                const disposition =
                    state?.disposition ?? row.defaultDisposition;
                const freight = Number(row.freight) || 0;
                const packages = Number(state?.packages ?? row.packages) || 0;
                if (disposition === 'delivery') {
                    sum.delivery += freight;
                } else {
                    sum.crossing += freight;
                }
                sum.packages += packages;
                return sum;
            },
            { packages: 0, delivery: 0, crossing: 0 },
        );

    const openReview = (event: FormEvent) => {
        event.preventDefault();
        const formElement = document.getElementById(
            'partload-inward-form',
        ) as HTMLFormElement | null;
        if (formElement && !formElement.reportValidity()) {
            return;
        }
        setConfirmErrors([]);

        if (mode === 'manual') {
            if (selectedManualBilties.length === 0) {
                setConfirmErrors([
                    'Select at least one Bilty for manual Inward.',
                ]);
                return;
            }
            const incomplete = selectedManualBilties.filter(
                (bilty) =>
                    !bilty.lr_number ||
                    !bilty.gr_date ||
                    !bilty.consignor_name ||
                    !bilty.consignee_name ||
                    !bilty.goods_name ||
                    !bilty.basis_of_booking ||
                    bilty.freight == null ||
                    !bilty.agent_name,
            );
            if (incomplete.length > 0) {
                setConfirmErrors([
                    `Goods Receipt fields are missing on ${incomplete
                        .map((bilty) => bilty.lr_number ?? 'a Bilty')
                        .join(', ')}.`,
                ]);
                return;
            }
            const fromName =
                stationOptions.find((s) => s.id === fromStationId)?.name ?? '—';
            const toName =
                stationOptions.find((s) => s.id === toStationId)?.name ?? '—';
            setReview({
                challanNumber: typedChallanNumber.trim(),
                inwardDate,
                from: fromName,
                to: toName,
                vehicle: '—',
                driver: driverName.trim() || '—',
                remark: remark.trim(),
                lines: selectedManualBilties.map((bilty) => {
                    const state = lineStates[bilty.id] ?? {
                        lorry_receipt_id: bilty.id,
                        disposition: bilty.default_disposition,
                        packages: bilty.packages,
                        weight_kg: bilty.weight_kg,
                        is_damaged: false,
                        remark: '',
                    };

                    return {
                        id: bilty.id,
                        biltyNumber: bilty.lr_number ?? '—',
                        consignee: bilty.consignee_name,
                        to: bilty.to_station_name,
                        dispatchedPackages: Number(bilty.packages) || 0,
                        dispatchedWeightKg: Number(bilty.weight_kg) || 0,
                        receivedPackages: Number(state.packages) || 0,
                        receivedWeightKg: Number(state.weight_kg) || 0,
                        damaged: state.is_damaged,
                        disposition: state.disposition,
                        note: state.remark.trim(),
                    };
                }),
            });
            setConfirmOpen(true);
            return;
        }

        if (!activeChallan) {
            return;
        }
        setReview({
            challanNumber: activeChallan.challan_number,
            inwardDate,
            from: activeChallan.from_station_name ?? '—',
            to: activeChallan.to_station_name ?? '—',
            vehicle: activeChallan.vehicle_registration ?? '—',
            driver: activeChallan.driver_name ?? '—',
            remark: remark.trim(),
            lines: activeChallan.lines.map((line) => {
                const state = lineState(line);

                return {
                    id: line.lorry_receipt_id,
                    biltyNumber: line.lr_number ?? '—',
                    consignee: line.consignee_name,
                    to: line.to_station_name,
                    dispatchedPackages: Number(line.packages) || 0,
                    dispatchedWeightKg: Number(line.weight_kg) || 0,
                    receivedPackages: Number(state.packages) || 0,
                    receivedWeightKg: Number(state.weight_kg) || 0,
                    damaged: state.is_damaged,
                    disposition: state.disposition,
                    note: state.remark.trim(),
                };
            }),
        });
        setConfirmOpen(true);
    };

    const submit = () => {
        if (mode === 'manual') {
            router.post(
                urls.store,
                {
                    challan_number: typedChallanNumber.trim(),
                    challan_date: typedChallanDate,
                    from_station_id: fromStationId,
                    to_station_id: toStationId,
                    driver_name: driverName.trim() || undefined,
                    inward_date: inwardDate || undefined,
                    remark: remark || undefined,
                    lines: selectedManualBilties.map((bilty) => {
                        const state = lineStates[bilty.id] ?? {
                            lorry_receipt_id: bilty.id,
                            disposition: bilty.default_disposition,
                            packages: bilty.packages,
                            weight_kg: bilty.weight_kg,
                            is_damaged: false,
                            remark: '',
                        };

                        return {
                            lorry_receipt_id: bilty.id,
                            disposition: state.disposition,
                            packages: state.packages,
                            weight_kg: state.weight_kg,
                            is_damaged: state.is_damaged,
                            remark: state.remark,
                        };
                    }),
                },
                {
                    onStart: () => setSubmitting(true),
                    onFinish: () => setSubmitting(false),
                    onSuccess: () => setConfirmOpen(false),
                    onError: (errors) =>
                        setConfirmErrors([...new Set(Object.values(errors))]),
                },
            );
            return;
        }

        if (!activeChallan) {
            return;
        }
        router.post(
            urls.store,
            {
                partload_challan_id: activeChallan.id,
                inward_date: inwardDate || undefined,
                remark: remark || undefined,
                lines: activeChallan.lines.map((line) => {
                    const state = lineState(line);

                    return {
                        lorry_receipt_id: line.lorry_receipt_id,
                        disposition: state.disposition,
                        packages: state.packages,
                        weight_kg: state.weight_kg,
                        is_damaged: state.is_damaged,
                        remark: state.remark,
                    };
                }),
            },
            {
                onStart: () => setSubmitting(true),
                onFinish: () => setSubmitting(false),
                onSuccess: () => setConfirmOpen(false),
                onError: (errors) =>
                    setConfirmErrors([...new Set(Object.values(errors))]),
            },
        );
    };

    return (
        <>
            <Head title="Create Inward Register" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Create Inward Register"
                    toolbar={
                        <div className="flex gap-2">
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.in_transit}>In Transit</Link>
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <Link href={urls.index}>Inward Register</Link>
                            </Button>
                        </div>
                    }
                >
                    <form
                        id="partload-inward-form"
                        onSubmit={openReview}
                        className="space-y-4 p-4"
                    >
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    mode === 'electronic'
                                        ? 'default'
                                        : 'outline'
                                }
                                onClick={() => setMode('electronic')}
                                disabled={eligibleChallans.length === 0}
                            >
                                From In Progress Challan
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant={
                                    mode === 'manual' ? 'default' : 'outline'
                                }
                                onClick={() => setMode('manual')}
                            >
                                Manual (typed Challan)
                            </Button>
                        </div>

                        {mode === 'manual' ? (
                            <div className="space-y-4">
                                <p className="text-sm text-muted-foreground">
                                    Legacy-compatible path: type the arriving
                                    Challan number and date, then select Bilties
                                    received at this Branch.
                                </p>
                                <div className="grid gap-3 md:grid-cols-3">
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="challan_number"
                                            required
                                        >
                                            Challan No.
                                        </Label>
                                        <Input
                                            id="challan_number"
                                            value={typedChallanNumber}
                                            onChange={(e) =>
                                                setTypedChallanNumber(
                                                    e.target.value,
                                                )
                                            }
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="challan_date" required>
                                            Challan Date
                                        </Label>
                                        <Input
                                            id="challan_date"
                                            type="date"
                                            value={typedChallanDate}
                                            onChange={(e) =>
                                                setTypedChallanDate(
                                                    e.target.value,
                                                )
                                            }
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="inward_date" required>
                                            Inward Date
                                        </Label>
                                        <Input
                                            id="inward_date"
                                            type="date"
                                            value={inwardDate}
                                            onChange={(e) =>
                                                setInwardDate(e.target.value)
                                            }
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="from_station_id"
                                            required
                                        >
                                            From Station
                                        </Label>
                                        <select
                                            id="from_station_id"
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                            value={fromStationId}
                                            onChange={(e) =>
                                                setFromStationId(e.target.value)
                                            }
                                            required
                                        >
                                            {stationOptions.map((station) => (
                                                <option
                                                    key={station.id}
                                                    value={station.id}
                                                >
                                                    {station.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="to_station_id" required>
                                            To Station
                                        </Label>
                                        <select
                                            id="to_station_id"
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                            value={toStationId}
                                            onChange={(e) =>
                                                setToStationId(e.target.value)
                                            }
                                            required
                                        >
                                            {stationOptions.map((station) => (
                                                <option
                                                    key={station.id}
                                                    value={station.id}
                                                >
                                                    {station.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="driver_name" required>
                                            Driver
                                        </Label>
                                        <Input
                                            id="driver_name"
                                            value={driverName}
                                            onChange={(e) =>
                                                setDriverName(e.target.value)
                                            }
                                            required
                                        />
                                    </div>
                                </div>
                                <div className="space-y-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <Label required>
                                            Goods Receipt lines (
                                            {selectedManualIds.length} selected)
                                        </Label>
                                        <div className="flex gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={
                                                    manualEligibleBilties.length ===
                                                        0 || allManualSelected
                                                }
                                                onClick={selectAllManual}
                                            >
                                                Select All
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={
                                                    selectedManualIds.length ===
                                                    0
                                                }
                                                onClick={() =>
                                                    setSelectedManualIds([])
                                                }
                                            >
                                                Clear
                                            </Button>
                                        </div>
                                    </div>
                                    {manualEligibleBilties.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            No eligible Partload Bilties are
                                            available for manual Inward.
                                        </p>
                                    ) : (
                                        <div className="max-h-64 space-y-2 overflow-y-auto rounded-md border p-2">
                                            {manualEligibleBilties.map(
                                                (bilty) => {
                                                    const checked =
                                                        selectedManualIds.includes(
                                                            bilty.id,
                                                        );
                                                    return (
                                                        <label
                                                            key={bilty.id}
                                                            className="flex items-start gap-2 rounded-md border p-2 text-sm"
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                className="mt-1"
                                                                checked={
                                                                    checked
                                                                }
                                                                onChange={() => {
                                                                    setSelectedManualIds(
                                                                        (
                                                                            prev,
                                                                        ) =>
                                                                            checked
                                                                                ? prev.filter(
                                                                                      (
                                                                                          id,
                                                                                      ) =>
                                                                                          id !==
                                                                                          bilty.id,
                                                                                  )
                                                                                : [
                                                                                      ...prev,
                                                                                      bilty.id,
                                                                                  ],
                                                                    );
                                                                    setLineStates(
                                                                        (
                                                                            prev,
                                                                        ) => ({
                                                                            ...prev,
                                                                            [bilty.id]:
                                                                                prev[
                                                                                    bilty
                                                                                        .id
                                                                                ] ?? {
                                                                                    lorry_receipt_id:
                                                                                        bilty.id,
                                                                                    disposition:
                                                                                        bilty.default_disposition,
                                                                                    packages:
                                                                                        String(
                                                                                            Math.round(
                                                                                                Number(
                                                                                                    bilty.packages,
                                                                                                ) ||
                                                                                                    0,
                                                                                            ),
                                                                                        ),
                                                                                    weight_kg:
                                                                                        bilty.weight_kg,
                                                                                    is_damaged: false,
                                                                                    remark: '',
                                                                                },
                                                                        }),
                                                                    );
                                                                }}
                                                            />
                                                            <span>
                                                                <span className="font-medium">
                                                                    {bilty.lr_number ??
                                                                        '—'}
                                                                </span>
                                                                <span className="text-muted-foreground">
                                                                    {' '}
                                                                    ·{' '}
                                                                    {bilty.from_station_name ??
                                                                        '—'}{' '}
                                                                    →{' '}
                                                                    {bilty.to_station_name ??
                                                                        '—'}
                                                                </span>
                                                            </span>
                                                        </label>
                                                    );
                                                },
                                            )}
                                        </div>
                                    )}
                                </div>
                                {selectedManualBilties.length > 0 ? (
                                    <ReceiptTotals
                                        totals={receiptTotals(
                                            selectedManualBilties.map(
                                                (bilty) => ({
                                                    id: bilty.id,
                                                    freight: bilty.freight,
                                                    defaultDisposition:
                                                        bilty.default_disposition,
                                                    packages: bilty.packages,
                                                }),
                                            ),
                                        )}
                                    />
                                ) : null}
                                <div className="flex justify-end gap-2">
                                    <Button type="submit" disabled={submitting}>
                                        Review & Create
                                    </Button>
                                </div>
                            </div>
                        ) : eligibleChallans.length === 0 ? (
                            <p className="rounded-md border bg-muted/20 p-4 text-sm text-muted-foreground">
                                No In Progress Challans are awaiting Inward. Use
                                Manual (typed Challan) for legacy-style
                                receiving.
                            </p>
                        ) : (
                            <>
                                <div className="grid gap-3 md:grid-cols-3">
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="partload_challan_id"
                                            required
                                        >
                                            In Progress Challan
                                        </Label>
                                        <select
                                            id="partload_challan_id"
                                            className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                            value={challanId}
                                            onChange={(e) =>
                                                setChallanId(e.target.value)
                                            }
                                            required
                                        >
                                            {eligibleChallans.map((c) => (
                                                <option key={c.id} value={c.id}>
                                                    {c.challan_number} (
                                                    {c.from_station_name ?? '—'}{' '}
                                                    → {c.to_station_name ?? '—'}
                                                    )
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="inward_date" required>
                                            Inward Date
                                        </Label>
                                        <Input
                                            id="inward_date"
                                            type="date"
                                            value={inwardDate}
                                            onChange={(e) =>
                                                setInwardDate(e.target.value)
                                            }
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="remark">Remark</Label>
                                        <Input
                                            id="remark"
                                            value={remark}
                                            onChange={(e) =>
                                                setRemark(e.target.value)
                                            }
                                            placeholder="Optional unloading note"
                                        />
                                    </div>
                                </div>

                                {activeChallan ? (
                                    <>
                                        <div className="grid gap-3 rounded-md border bg-muted/20 p-3 text-sm md:grid-cols-4">
                                            <div>
                                                <span className="text-muted-foreground">
                                                    Route:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {
                                                        activeChallan.from_station_name
                                                    }{' '}
                                                    →{' '}
                                                    {
                                                        activeChallan.to_station_name
                                                    }
                                                </span>
                                            </div>
                                            <div>
                                                <span className="text-muted-foreground">
                                                    Vehicle:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {activeChallan.vehicle_registration ??
                                                        '—'}
                                                </span>
                                            </div>
                                            <div>
                                                <span className="text-muted-foreground">
                                                    Driver:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {activeChallan.driver_name ??
                                                        '—'}
                                                </span>
                                            </div>
                                            <div>
                                                <span className="text-muted-foreground">
                                                    Bilties:{' '}
                                                </span>
                                                <span className="font-medium">
                                                    {activeChallan.lines.length}
                                                </span>
                                            </div>
                                        </div>

                                        <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                            Goods Receipt — number, date,
                                            parties, goods, basis, freight, and
                                            agent stay on the Bilty
                                        </p>
                                        <div className="overflow-x-auto rounded-md border">
                                            <table className="w-full min-w-[1200px] text-left text-sm">
                                                <thead className="border-b bg-muted/40 text-muted-foreground">
                                                    <tr>
                                                        <th className="px-3 py-2 font-medium">
                                                            G.R. No.
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Parties
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Goods
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Basis / Freight
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Dispatched
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Received Pkgs{' '}
                                                            <span
                                                                className="text-destructive"
                                                                aria-hidden
                                                            >
                                                                *
                                                            </span>
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Received Weight (kg){' '}
                                                            <span
                                                                className="text-destructive"
                                                                aria-hidden
                                                            >
                                                                *
                                                            </span>
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Damaged
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Disposition{' '}
                                                            <span
                                                                className="text-destructive"
                                                                aria-hidden
                                                            >
                                                                *
                                                            </span>
                                                        </th>
                                                        <th className="px-3 py-2 font-medium">
                                                            Note
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {activeChallan.lines.map(
                                                        (line) => {
                                                            const st =
                                                                lineStates[
                                                                    line
                                                                        .lorry_receipt_id
                                                                ];
                                                            return (
                                                                <tr
                                                                    key={
                                                                        line.lorry_receipt_id
                                                                    }
                                                                    className="border-b last:border-0"
                                                                >
                                                                    <td className="px-3 py-2 font-medium">
                                                                        {
                                                                            line.lr_number
                                                                        }
                                                                        <div className="text-xs text-muted-foreground">
                                                                            {line.gr_date ??
                                                                                '—'}{' '}
                                                                            · To{' '}
                                                                            {line.to_station_name ??
                                                                                '—'}
                                                                        </div>
                                                                    </td>
                                                                    <td className="px-3 py-2 text-xs">
                                                                        <div>
                                                                            {line.consignor_name ??
                                                                                '—'}
                                                                        </div>
                                                                        <div className="text-muted-foreground">
                                                                            →{' '}
                                                                            {line.consignee_name ??
                                                                                '—'}
                                                                        </div>
                                                                        <div className="text-muted-foreground">
                                                                            Agent{' '}
                                                                            {line.agent_name ??
                                                                                '—'}
                                                                        </div>
                                                                    </td>
                                                                    <td className="px-3 py-2 text-xs">
                                                                        {line.goods_name ??
                                                                            '—'}
                                                                    </td>
                                                                    <td className="px-3 py-2 text-xs">
                                                                        <div>
                                                                            {line.basis_of_booking ??
                                                                                '—'}
                                                                        </div>
                                                                        <div className="tabular-nums">
                                                                            {formatInr(
                                                                                line.freight ??
                                                                                    0,
                                                                            )}
                                                                        </div>
                                                                    </td>
                                                                    <td className="px-3 py-2 text-xs">
                                                                        <div>
                                                                            {formatQuantity(
                                                                                line.packages,
                                                                            )}{' '}
                                                                            pkg
                                                                        </div>
                                                                        <div className="text-muted-foreground">
                                                                            {formatKgAsMt(
                                                                                line.weight_kg,
                                                                            )}
                                                                        </div>
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        <NumericInput
                                                                            integer
                                                                            min={
                                                                                0
                                                                            }
                                                                            required
                                                                            className="h-9 w-24 text-right tabular-nums"
                                                                            value={
                                                                                st?.packages ??
                                                                                ''
                                                                            }
                                                                            onChange={(
                                                                                value,
                                                                            ) =>
                                                                                updateLine(
                                                                                    line.lorry_receipt_id,
                                                                                    {
                                                                                        packages:
                                                                                            value,
                                                                                    },
                                                                                )
                                                                            }
                                                                        />
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        <NumericInput
                                                                            decimals={
                                                                                3
                                                                            }
                                                                            min={
                                                                                0
                                                                            }
                                                                            required
                                                                            className="h-9 w-28 text-right tabular-nums"
                                                                            value={
                                                                                st?.weight_kg ??
                                                                                ''
                                                                            }
                                                                            onChange={(
                                                                                value,
                                                                            ) =>
                                                                                updateLine(
                                                                                    line.lorry_receipt_id,
                                                                                    {
                                                                                        weight_kg:
                                                                                            value,
                                                                                    },
                                                                                )
                                                                            }
                                                                        />
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={
                                                                                st?.is_damaged ??
                                                                                false
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                updateLine(
                                                                                    line.lorry_receipt_id,
                                                                                    {
                                                                                        is_damaged:
                                                                                            e
                                                                                                .target
                                                                                                .checked,
                                                                                    },
                                                                                )
                                                                            }
                                                                            aria-label={`Damaged ${line.lr_number}`}
                                                                        />
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        <select
                                                                            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                                                            required
                                                                            aria-label={`Disposition ${line.lr_number ?? line.lorry_receipt_id}`}
                                                                            value={
                                                                                st?.disposition ??
                                                                                line.default_disposition
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                updateLine(
                                                                                    line.lorry_receipt_id,
                                                                                    {
                                                                                        disposition:
                                                                                            e
                                                                                                .target
                                                                                                .value as
                                                                                                | 'delivery'
                                                                                                | 'forward',
                                                                                    },
                                                                                )
                                                                            }
                                                                        >
                                                                            <option value="delivery">
                                                                                Delivery
                                                                                (receive
                                                                                locally)
                                                                            </option>
                                                                            <option value="forward">
                                                                                Forward
                                                                                (transship)
                                                                            </option>
                                                                        </select>
                                                                    </td>
                                                                    <td className="px-3 py-2">
                                                                        <Input
                                                                            className="h-9 w-36"
                                                                            value={
                                                                                st?.remark ??
                                                                                ''
                                                                            }
                                                                            onChange={(
                                                                                e,
                                                                            ) =>
                                                                                updateLine(
                                                                                    line.lorry_receipt_id,
                                                                                    {
                                                                                        remark: e
                                                                                            .target
                                                                                            .value,
                                                                                    },
                                                                                )
                                                                            }
                                                                            placeholder="Line note"
                                                                        />
                                                                    </td>
                                                                </tr>
                                                            );
                                                        },
                                                    )}
                                                </tbody>
                                            </table>
                                        </div>
                                        {activeChallan ? (
                                            <ReceiptTotals
                                                totals={receiptTotals(
                                                    activeChallan.lines.map(
                                                        (line) => ({
                                                            id: line.lorry_receipt_id,
                                                            freight:
                                                                line.freight,
                                                            defaultDisposition:
                                                                line.default_disposition,
                                                            packages:
                                                                line.packages,
                                                        }),
                                                    ),
                                                )}
                                            />
                                        ) : null}

                                        <div className="flex justify-end gap-2">
                                            <Button
                                                type="submit"
                                                disabled={submitting}
                                                className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                            >
                                                Review Inward Entry
                                            </Button>
                                        </div>
                                    </>
                                ) : null}
                            </>
                        )}
                    </form>
                </AppIndexListCard>
            </AppIndexPage>

            <PartloadInwardConfirmationDialog
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                review={review}
                processing={submitting}
                errors={confirmErrors}
                onConfirm={submit}
            />
        </>
    );
}
