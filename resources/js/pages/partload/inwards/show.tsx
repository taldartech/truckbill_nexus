import { Head, Link } from '@inertiajs/react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { formatKgAsMt, formatQuantity } from '@/lib/display-format';

type Props = {
    inward: {
        id: string;
        inward_number: string;
        inward_date: string | null;
        challan_number: string | null;
        from_station_name: string | null;
        to_station_name: string | null;
        lines: Array<{
            id: string;
            lr_number: string | null;
            dispatched_packages?: string;
            dispatched_weight_kg?: string;
            packages: string;
            weight_kg: string;
            shortage_packages?: string;
            shortage_weight_kg?: string;
            is_damaged?: boolean;
            disposition_label: string;
            create_dr_url: string | null;
        }>;
    };
    urls: { index?: string; create?: string; challan: string | null };
};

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
                            {urls.create ? (
                                <Button asChild variant="outline" size="sm">
                                    <Link href={urls.create}>New Inward</Link>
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
                    <div className="grid gap-3 p-4 md:grid-cols-3">
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Date
                            </div>
                            <div className="font-medium">
                                {inward.inward_date}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Challan
                            </div>
                            <div className="font-medium">
                                {inward.challan_number}
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-muted-foreground">
                                Route
                            </div>
                            <div className="font-medium">
                                {inward.from_station_name} →{' '}
                                {inward.to_station_name}
                            </div>
                        </div>
                    </div>
                    <div className="border-t px-4 py-3 text-sm">
                        <div className="font-medium">
                            Goods receipt reconciliation
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Dispatched quantities come from the incoming
                            Challan; received values are what was recorded on
                            Inward.
                        </p>
                    </div>
                    <div className="overflow-x-auto border-t">
                        <table className="w-full min-w-[720px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Bilty
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Dispatched
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Received
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Shortage / Damage
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Disposition
                                    </th>
                                    <th className="px-3 py-2 font-medium" />
                                </tr>
                            </thead>
                            <tbody>
                                {inward.lines.map((line) => (
                                    <tr
                                        key={line.id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-3 py-2 font-medium">
                                            {line.lr_number}
                                        </td>
                                        <td className="px-3 py-2 text-xs">
                                            <div>
                                                {formatQuantity(
                                                    line.dispatched_packages ??
                                                        line.packages,
                                                )}{' '}
                                                pkg
                                            </div>
                                            <div className="text-muted-foreground">
                                                {formatKgAsMt(
                                                    line.dispatched_weight_kg ??
                                                        line.weight_kg,
                                                )}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2 text-xs">
                                            <div>
                                                {formatQuantity(line.packages)}{' '}
                                                pkg
                                            </div>
                                            <div className="text-muted-foreground">
                                                {formatKgAsMt(line.weight_kg)}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2">
                                            {(line.shortage_packages &&
                                                Number(line.shortage_packages) >
                                                    0) ||
                                            (line.shortage_weight_kg &&
                                                Number(
                                                    line.shortage_weight_kg,
                                                ) > 0)
                                                ? `${formatQuantity(line.shortage_packages ?? '0')} pkg / ${formatKgAsMt(line.shortage_weight_kg ?? '0')}`
                                                : 'None'}
                                            {line.is_damaged
                                                ? ' · Damaged'
                                                : ''}
                                        </td>
                                        <td className="px-3 py-2">
                                            {line.disposition_label}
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
                                ))}
                            </tbody>
                        </table>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
