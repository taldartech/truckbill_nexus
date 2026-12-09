import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatKgAsMt, formatQuantity } from '@/lib/display-format';

type StationOption = { id: string; name: string };
type VehicleOption = {
    id: string;
    label?: string;
    registration_number?: string;
};
type DriverOption = { id: string; name: string };

type EligibleRow = {
    id: string;
    lorry_receipt_id: string;
    partload_inward_line_id?: string;
    lr_number: string;
    lr_date: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    consignee_name: string | null;
    goods_name: string;
    packages: string;
    weight_kg: string;
};

type Props = {
    stations: StationOption[];
    trucks: VehicleOption[];
    drivers: DriverOption[];
    bilties: EligibleRow[];
    inwardDetails: EligibleRow[];
    defaultDate: string;
    errors?: Record<string, string>;
    urls: { print: string; pending_loading: string };
};

export default function PartloadLoadingReportCreate({
    stations,
    trucks,
    drivers,
    bilties,
    inwardDetails,
    defaultDate,
    errors = {},
    urls,
}: Props) {
    const [fromStationId, setFromStationId] = useState('');
    const [toStationId, setToStationId] = useState('');
    const [vehicleId, setVehicleId] = useState('');
    const [driverPartyId, setDriverPartyId] = useState('');
    const [driverName, setDriverName] = useState('');
    const [date, setDate] = useState(defaultDate);
    const [remark, setRemark] = useState('');
    const [selectedKeys, setSelectedKeys] = useState<Record<string, boolean>>(
        {},
    );
    const [markaByKey, setMarkaByKey] = useState<Record<string, string>>({});

    const rows = [
        ...bilties.map((b) => ({
            key: `lr:${b.id}`,
            kind: 'Booking',
            ...b,
        })),
        ...inwardDetails.map((d) => ({
            key: `inward:${d.id}`,
            kind: 'Transshipment',
            ...d,
        })),
    ];

    const toggleRow = (key: string) => {
        setSelectedKeys((prev) => ({ ...prev, [key]: !prev[key] }));
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        const details = rows
            .filter((row) => selectedKeys[row.key])
            .map((row) => ({
                lorry_receipt_id: row.lorry_receipt_id,
                partload_inward_line_id: row.partload_inward_line_id ?? null,
                private_marka: markaByKey[row.key] || null,
            }));

        router.post(urls.print, {
            from_station_id: fromStationId,
            to_station_id: toStationId,
            vehicle_id: vehicleId,
            driver_party_id: driverPartyId || null,
            driver_name: driverName || null,
            date,
            remark: remark || null,
            details,
        });
    };

    return (
        <>
            <Head title="Loading Report" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Generate Loading Report"
                    toolbar={
                        <Button asChild variant="outline" size="sm">
                            <Link href={urls.pending_loading}>
                                Pending Loading
                            </Link>
                        </Button>
                    }
                >
                    <form onSubmit={handleSubmit} className="space-y-4 p-4">
                        <div className="grid gap-3 md:grid-cols-3">
                            <div className="space-y-1">
                                <Label htmlFor="from_station_id" required>
                                    From Station
                                </Label>
                                <select
                                    id="from_station_id"
                                    value={fromStationId}
                                    onChange={(e) =>
                                        setFromStationId(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    required
                                >
                                    <option value="">Select station…</option>
                                    {stations.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name}
                                        </option>
                                    ))}
                                </select>
                                {errors.from_station_id ? (
                                    <p className="text-xs text-destructive">
                                        {errors.from_station_id}
                                    </p>
                                ) : null}
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="to_station_id" required>
                                    To Station
                                </Label>
                                <select
                                    id="to_station_id"
                                    value={toStationId}
                                    onChange={(e) =>
                                        setToStationId(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    required
                                >
                                    <option value="">Select station…</option>
                                    {stations.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="vehicle_id" required>
                                    Vehicle / Truck
                                </Label>
                                <select
                                    id="vehicle_id"
                                    value={vehicleId}
                                    onChange={(e) =>
                                        setVehicleId(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                    required
                                >
                                    <option value="">Select vehicle…</option>
                                    {trucks.map((t) => (
                                        <option key={t.id} value={t.id}>
                                            {t.label ?? t.registration_number}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="driver_party_id">Driver</Label>
                                <select
                                    id="driver_party_id"
                                    value={driverPartyId}
                                    onChange={(e) =>
                                        setDriverPartyId(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                                >
                                    <option value="">Select driver…</option>
                                    {drivers.map((d) => (
                                        <option key={d.id} value={d.id}>
                                            {d.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="driver_name">
                                    Driver Name (optional)
                                </Label>
                                <Input
                                    id="driver_name"
                                    value={driverName}
                                    onChange={(e) =>
                                        setDriverName(e.target.value)
                                    }
                                />
                            </div>
                            <div className="space-y-1">
                                <Label htmlFor="date" required>
                                    Report Date
                                </Label>
                                <Input
                                    id="date"
                                    type="date"
                                    value={date}
                                    onChange={(e) => setDate(e.target.value)}
                                    required
                                />
                            </div>
                            <div className="space-y-1 md:col-span-3">
                                <Label htmlFor="remark">Remark</Label>
                                <Input
                                    id="remark"
                                    value={remark}
                                    onChange={(e) => setRemark(e.target.value)}
                                />
                            </div>
                        </div>

                        {errors.details ? (
                            <p className="text-sm text-destructive">
                                {errors.details}
                            </p>
                        ) : null}

                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[760px] text-left text-sm">
                                <thead className="border-b text-muted-foreground">
                                    <tr>
                                        <th className="px-2 py-2">Select</th>
                                        <th className="px-2 py-2">Source</th>
                                        <th className="px-2 py-2">Bilty</th>
                                        <th className="px-2 py-2">Station</th>
                                        <th className="px-2 py-2">Consignee</th>
                                        <th className="px-2 py-2">Goods</th>
                                        <th className="px-2 py-2">Pkgs</th>
                                        <th className="px-2 py-2">Weight</th>
                                        <th className="px-2 py-2">
                                            Private Marka
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((row) => (
                                        <tr
                                            key={row.key}
                                            className="border-b border-border/60"
                                        >
                                            <td className="px-2 py-2">
                                                <input
                                                    type="checkbox"
                                                    checked={Boolean(
                                                        selectedKeys[row.key],
                                                    )}
                                                    onChange={() =>
                                                        toggleRow(row.key)
                                                    }
                                                />
                                            </td>
                                            <td className="px-2 py-2">
                                                {row.kind}
                                            </td>
                                            <td className="px-2 py-2 font-medium">
                                                {row.lr_number}
                                            </td>
                                            <td className="px-2 py-2">
                                                {row.to_station_name ?? '—'}
                                            </td>
                                            <td className="px-2 py-2">
                                                {row.consignee_name ?? '—'}
                                            </td>
                                            <td className="px-2 py-2">
                                                {row.goods_name}
                                            </td>
                                            <td className="px-2 py-2">
                                                {formatQuantity(row.packages)}
                                            </td>
                                            <td className="px-2 py-2">
                                                {formatKgAsMt(row.weight_kg)}
                                            </td>
                                            <td className="px-2 py-2">
                                                <Input
                                                    className="h-9"
                                                    value={
                                                        markaByKey[row.key] ??
                                                        ''
                                                    }
                                                    onChange={(e) =>
                                                        setMarkaByKey(
                                                            (prev) => ({
                                                                ...prev,
                                                                [row.key]:
                                                                    e.target
                                                                        .value,
                                                            }),
                                                        )
                                                    }
                                                />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <Button
                            type="submit"
                            className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                        >
                            Print Loading Report
                        </Button>
                    </form>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
