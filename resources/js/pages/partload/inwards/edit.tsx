import { Head, Link, router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NumericInput } from '@/components/numeric-input';
import { formatInr } from '@/lib/money';

type Line = {
    id: string;
    lr_number: string | null;
    gr_date?: string | null;
    consignor_name?: string | null;
    consignee_name?: string | null;
    goods_name?: string | null;
    basis_of_booking?: string | null;
    freight?: string;
    agent_name?: string | null;
    packages: string;
    weight_kg: string;
    dispatched_packages?: string;
    dispatched_weight_kg?: string;
    is_damaged?: boolean;
    disposition: 'delivery' | 'forward';
    status_label?: string;
    locked?: boolean;
    remark?: string | null;
};

type Props = {
    inward: {
        id: string;
        inward_number: string;
        inward_date: string | null;
        challan_number: string | null;
        challan_date?: string | null;
        from_station_name: string | null;
        to_station_name: string | null;
        vehicle_registration?: string | null;
        driver_name?: string | null;
        remark?: string | null;
        manual?: boolean;
        lines: Line[];
    };
    urls: { index: string; show: string; update: string };
};

export default function PartloadInwardEdit({ inward, urls }: Props) {
    const [inwardDate, setInwardDate] = useState(inward.inward_date ?? '');
    const [challanNumber, setChallanNumber] = useState(
        inward.challan_number ?? '',
    );
    const [challanDate, setChallanDate] = useState(inward.challan_date ?? '');
    const [driverName, setDriverName] = useState(inward.driver_name ?? '');
    const [remark, setRemark] = useState(inward.remark ?? '');
    const [lines, setLines] = useState(inward.lines);
    const [submitting, setSubmitting] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);

    const patchLine = (id: string, patch: Partial<Line>) => {
        setLines((current) =>
            current.map((line) =>
                line.id === id ? { ...line, ...patch } : line,
            ),
        );
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setErrors([]);
        router.put(
            urls.update,
            {
                inward_date: inwardDate,
                remark: remark || null,
                challan_number: inward.manual ? challanNumber : undefined,
                challan_date: inward.manual ? challanDate : undefined,
                driver_name: inward.manual ? driverName : undefined,
                lines: lines.map((line) => ({
                    id: line.id,
                    disposition: line.disposition,
                    packages: line.packages,
                    weight_kg: line.weight_kg,
                    is_damaged: line.is_damaged ?? false,
                    remark: line.remark ?? '',
                })),
            },
            {
                onStart: () => setSubmitting(true),
                onFinish: () => setSubmitting(false),
                onError: (formErrors) =>
                    setErrors([...new Set(Object.values(formErrors))]),
            },
        );
    };

    return (
        <>
            <Head title={`Edit Inward ${inward.inward_number}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Edit Inward ${inward.inward_number}`}
                    toolbar={
                        <Button asChild variant="outline" size="sm">
                            <Link href={urls.show}>Back</Link>
                        </Button>
                    }
                >
                    <form onSubmit={submit} className="space-y-4 p-4">
                        <div className="grid gap-3 md:grid-cols-3">
                            <div className="space-y-1">
                                <Label htmlFor="inward_date" required>
                                    Date
                                </Label>
                                <Input
                                    id="inward_date"
                                    type="date"
                                    required
                                    value={inwardDate}
                                    onChange={(event) =>
                                        setInwardDate(event.target.value)
                                    }
                                />
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    From Station
                                </div>
                                <div className="font-medium">
                                    {inward.from_station_name ?? '—'}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    To Station
                                </div>
                                <div className="font-medium">
                                    {inward.to_station_name ?? '—'}
                                </div>
                            </div>
                            {inward.manual ? (
                                <>
                                    <div className="space-y-1">
                                        <Label
                                            htmlFor="challan_number"
                                            required
                                        >
                                            Challan No.
                                        </Label>
                                        <Input
                                            id="challan_number"
                                            required
                                            value={challanNumber}
                                            onChange={(event) =>
                                                setChallanNumber(
                                                    event.target.value,
                                                )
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
                                                setChallanDate(
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                    <div className="space-y-1">
                                        <Label htmlFor="driver_name" required>
                                            Driver
                                        </Label>
                                        <Input
                                            id="driver_name"
                                            required
                                            value={driverName}
                                            onChange={(event) =>
                                                setDriverName(
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                </>
                            ) : (
                                <>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Challan No.
                                        </div>
                                        <div className="font-medium">
                                            {inward.challan_number ?? '—'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Truck
                                        </div>
                                        <div className="font-medium">
                                            {inward.vehicle_registration ?? '—'}
                                        </div>
                                    </div>
                                    <div>
                                        <div className="text-xs text-muted-foreground">
                                            Driver
                                        </div>
                                        <div className="font-medium">
                                            {inward.driver_name ?? '—'}
                                        </div>
                                    </div>
                                </>
                            )}
                            <div className="space-y-1 md:col-span-3">
                                <Label htmlFor="remark">Remark</Label>
                                <Input
                                    id="remark"
                                    value={remark}
                                    onChange={(event) =>
                                        setRemark(event.target.value)
                                    }
                                />
                            </div>
                        </div>

                        <div className="overflow-x-auto rounded-md border">
                            <table className="w-full min-w-[980px] text-left text-sm">
                                <thead className="border-b bg-muted/40 text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 font-medium">
                                            G.R. No.
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Goods
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Freight
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Received Pkgs
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Received Weight (KG)
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Damaged
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Disposition
                                        </th>
                                        <th className="px-3 py-2 font-medium">
                                            Status
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {lines.map((line) => (
                                        <tr
                                            key={line.id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {line.lr_number}
                                                <div className="text-xs text-muted-foreground">
                                                    {line.consignor_name ?? '—'}{' '}
                                                    →{' '}
                                                    {line.consignee_name ?? '—'}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2 text-xs">
                                                {line.goods_name ?? '—'}
                                                <div className="text-muted-foreground">
                                                    {line.basis_of_booking ??
                                                        '—'}
                                                    {line.agent_name
                                                        ? ` · ${line.agent_name}`
                                                        : ''}
                                                </div>
                                            </td>
                                            <td className="px-3 py-2 tabular-nums">
                                                {formatInr(line.freight ?? 0)}
                                            </td>
                                            <td className="px-3 py-2">
                                                <NumericInput
                                                    integer
                                                    min={0}
                                                    required
                                                    disabled={line.locked}
                                                    className="h-9 w-24 text-right tabular-nums"
                                                    value={line.packages}
                                                    onChange={(value) =>
                                                        patchLine(line.id, {
                                                            packages: value,
                                                        })
                                                    }
                                                />
                                            </td>
                                            <td className="px-3 py-2">
                                                <NumericInput
                                                    decimals={3}
                                                    min={0}
                                                    required
                                                    disabled={line.locked}
                                                    className="h-9 w-28 text-right tabular-nums"
                                                    value={line.weight_kg}
                                                    onChange={(value) =>
                                                        patchLine(line.id, {
                                                            weight_kg: value,
                                                        })
                                                    }
                                                />
                                            </td>
                                            <td className="px-3 py-2">
                                                <input
                                                    type="checkbox"
                                                    checked={
                                                        line.is_damaged ?? false
                                                    }
                                                    disabled={line.locked}
                                                    aria-label={`Damaged ${line.lr_number}`}
                                                    onChange={(event) =>
                                                        patchLine(line.id, {
                                                            is_damaged:
                                                                event.target
                                                                    .checked,
                                                        })
                                                    }
                                                />
                                            </td>
                                            <td className="px-3 py-2">
                                                <select
                                                    className="h-9 rounded-md border border-input bg-background px-2 text-sm disabled:opacity-60"
                                                    required
                                                    disabled={line.locked}
                                                    value={line.disposition}
                                                    aria-label={`Disposition ${line.lr_number}`}
                                                    onChange={(event) =>
                                                        patchLine(line.id, {
                                                            disposition: event
                                                                .target
                                                                .value as
                                                                | 'delivery'
                                                                | 'forward',
                                                        })
                                                    }
                                                >
                                                    <option value="delivery">
                                                        Delivery
                                                    </option>
                                                    <option value="forward">
                                                        Forward
                                                    </option>
                                                </select>
                                            </td>
                                            <td className="px-3 py-2">
                                                {line.status_label ?? '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {errors.length > 0 ? (
                            <ul className="list-disc space-y-1 pl-5 text-sm text-destructive">
                                {errors.map((error) => (
                                    <li key={error}>{error}</li>
                                ))}
                            </ul>
                        ) : null}

                        <div className="flex justify-end gap-2">
                            <Button asChild type="button" variant="outline">
                                <Link href={urls.index}>Cancel</Link>
                            </Button>
                            <Button type="submit" disabled={submitting}>
                                Save Inward
                            </Button>
                        </div>
                    </form>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
