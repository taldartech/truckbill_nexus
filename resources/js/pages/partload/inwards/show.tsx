import { Head, Link } from '@inertiajs/react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { formatWeightKg, formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';

type InwardLine = {
    id: string;
    lr_number: string | null;
    consignor_name?: string | null;
    consignee_name?: string | null;
    goods_name?: string | null;
    goods_type_name?: string | null;
    gr_date?: string | null;
    basis_of_booking?: string | null;
    freight?: string;
    agent_name?: string | null;
    dispatched_packages?: string;
    dispatched_weight_kg?: string;
    packages: string;
    weight_kg: string;
    shortage_packages?: string;
    shortage_weight_kg?: string;
    is_damaged?: boolean;
    disposition_label: string;
    status_label?: string;
    remark?: string | null;
    create_dr_url: string | null;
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
        total_packages?: string;
        total_delivery_freight?: string;
        total_crossing_freight?: string;
        can_edit?: boolean;
        lines: InwardLine[];
    };
    urls: {
        index?: string;
        create?: string;
        edit?: string;
        challan: string | null;
    };
};

function Field({
    label,
    value,
}: {
    label: string;
    value: string | null | undefined;
}) {
    return (
        <div>
            <div className="text-xs text-muted-foreground">{label}</div>
            <div className="font-medium">{value || '—'}</div>
        </div>
    );
}

export default function PartloadInwardShow({ inward, urls }: Props) {
    return (
        <>
            <Head title={`Inward ${inward.inward_number}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Inward ${inward.inward_number}`}
                    toolbar={
                        <div className="flex flex-wrap gap-2">
                            {urls.index ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.index}>Register</Link>
                                </Button>
                            ) : null}
                            {inward.can_edit && urls.edit ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.edit}>Edit</Link>
                                </Button>
                            ) : null}
                            {urls.challan ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.challan}>
                                        View Challan
                                    </Link>
                                </Button>
                            ) : null}
                        </div>
                    }
                >
                    <div className="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Field label="Date" value={inward.inward_date} />
                        <Field
                            label="From Station"
                            value={inward.from_station_name}
                        />
                        <Field
                            label="To Station"
                            value={inward.to_station_name}
                        />
                        <Field
                            label="Truck"
                            value={inward.vehicle_registration}
                        />
                        <Field label="Driver" value={inward.driver_name} />
                        <Field
                            label="Challan No"
                            value={inward.challan_number}
                        />
                        <Field
                            label="Challan Date"
                            value={inward.challan_date}
                        />
                        <Field label="Remark" value={inward.remark} />
                    </div>
                    <div className="grid gap-3 border-t px-4 py-3 text-sm sm:grid-cols-3">
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Total Packages
                            </div>
                            <div className="font-medium tabular-nums">
                                {formatQuantity(inward.total_packages ?? '0')}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Delivery Freight
                            </div>
                            <div className="font-medium tabular-nums">
                                {formatInr(inward.total_delivery_freight ?? 0)}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Crossing Freight
                            </div>
                            <div className="font-medium tabular-nums">
                                {formatInr(inward.total_crossing_freight ?? 0)}
                            </div>
                        </div>
                    </div>
                    <div className="overflow-x-auto border-t">
                        <table className="w-full min-w-[960px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">#</th>
                                    <th className="px-3 py-2 font-medium">
                                        GR No
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Consignor
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Consignee
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Goods
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Pkg
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Weight
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Freight
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Route
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Shortage / Damage
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    <th className="px-3 py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {inward.lines.map((line, index) => {
                                    const shortage =
                                        (line.shortage_packages &&
                                            Number(line.shortage_packages) >
                                                0) ||
                                        (line.shortage_weight_kg &&
                                            Number(line.shortage_weight_kg) >
                                                0);

                                    return (
                                        <tr
                                            key={line.id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2">
                                                {index + 1}
                                            </td>
                                            <td className="px-3 py-2 font-medium">
                                                {line.lr_number}
                                                {line.gr_date ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        {line.gr_date}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="px-3 py-2">
                                                {line.consignor_name ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {line.consignee_name ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {line.goods_name ??
                                                    line.goods_type_name ??
                                                    '—'}
                                                {line.basis_of_booking ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        {line.basis_of_booking}
                                                        {line.agent_name
                                                            ? ` · ${line.agent_name}`
                                                            : ''}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatQuantity(line.packages)}
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {formatWeightKg(line.weight_kg)}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatInr(line.freight ?? 0)}
                                            </td>
                                            <td className="px-3 py-2">
                                                {line.disposition_label}
                                            </td>
                                            <td className="px-3 py-2">
                                                {shortage
                                                    ? `${formatQuantity(line.shortage_packages ?? '0')} pkg / ${formatWeightKg(line.shortage_weight_kg ?? '0')}`
                                                    : 'None'}
                                                {line.is_damaged
                                                    ? ' · Damaged'
                                                    : ''}
                                            </td>
                                            <td className="px-3 py-2">
                                                {line.status_label ?? '—'}
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                {line.create_dr_url ? (
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        variant="outline"
                                                    >
                                                        <Link
                                                            href={
                                                                line.create_dr_url
                                                            }
                                                        >
                                                            Create DR
                                                        </Link>
                                                    </Button>
                                                ) : null}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
