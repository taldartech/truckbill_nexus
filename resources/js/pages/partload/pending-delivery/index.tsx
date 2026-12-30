import { Head, Link } from '@inertiajs/react';
import { Plus, Truck } from 'lucide-react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { IndexHeaderAction } from '@/components/index-header-action';
import { IndexStats } from '@/components/index-stats';
import { Button } from '@/components/ui/button';
import { formatQuantity, formatWeightKg } from '@/lib/display-format';

type PendingDeliveryRow = {
    id: string;
    inward_number: string | null;
    lr_number: string | null;
    billing_customer_name: string | null;
    to_station_name: string | null;
    packages: string;
    weight_kg: string;
    create_dr_url: string;
};

type Props = {
    permissions: { can_create_dr: boolean };
    rows: PendingDeliveryRow[];
    totals: {
        count: number;
        packages: string;
        weight_kg: string;
    };
    urls: {
        index: string;
        in_transit: string;
        create_dr: string;
    };
};

export default function PartloadPendingDeliveryIndex({
    permissions,
    rows,
    totals,
    urls,
}: Props) {
    return (
        <>
            <Head title="Pending Delivery" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Pending Delivery"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            <IndexHeaderAction
                                href={urls.in_transit}
                                icon={Truck}
                            >
                                In Transit
                            </IndexHeaderAction>
                            {permissions.can_create_dr ? (
                                <IndexHeaderAction
                                    href={urls.create_dr}
                                    icon={Plus}
                                    primary
                                >
                                    Create Delivery Receipt
                                </IndexHeaderAction>
                            ) : null}
                        </div>
                    }
                >
                    <IndexStats
                        items={[
                            { label: 'Pending', value: totals.count },
                            {
                                label: 'Packages',
                                value: formatQuantity(totals.packages),
                            },
                            {
                                label: 'Weight',
                                value: formatWeightKg(totals.weight_kg),
                            },
                        ]}
                    />

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[960px] text-left">
                            <thead>
                                <tr>
                                    <th>Inward</th>
                                    <th>Bilty</th>
                                    <th>Customer</th>
                                    <th>To Station</th>
                                    <th>Packages</th>
                                    <th>Weight</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={7}>
                                            <p className="app-index-empty">
                                                No Delivery-disposition Inward
                                                lines are awaiting a Delivery
                                                Receipt.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium">
                                                {row.inward_number ?? '—'}
                                            </td>
                                            <td>{row.lr_number ?? '—'}</td>
                                            <td>
                                                {row.billing_customer_name ??
                                                    '—'}
                                            </td>
                                            <td>
                                                {row.to_station_name ?? '—'}
                                            </td>
                                            <td>
                                                {formatQuantity(row.packages)}
                                            </td>
                                            <td>
                                                {formatWeightKg(row.weight_kg)}
                                            </td>
                                            <td className="text-right">
                                                {permissions.can_create_dr ? (
                                                    <Button
                                                        asChild
                                                        variant="outline"
                                                        size="sm"
                                                    >
                                                        <Link
                                                            href={
                                                                row.create_dr_url
                                                            }
                                                        >
                                                            <Plus
                                                                className="size-3.5"
                                                                aria-hidden
                                                            />
                                                            Create DR
                                                        </Link>
                                                    </Button>
                                                ) : null}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
