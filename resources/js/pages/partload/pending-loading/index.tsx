import { Head, router } from '@inertiajs/react';
import { FileSearch, Plus, Receipt } from 'lucide-react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import {
    IndexFilterBar,
    IndexFilterSelect,
} from '@/components/index-filter-bar';
import { IndexHeaderAction } from '@/components/index-header-action';
import { IndexStats } from '@/components/index-stats';
import { formatDisplayDate } from '@/lib/dates';
import {
    formatAmount,
    formatQuantity,
    formatWeightKg,
} from '@/lib/display-format';

type PendingRow = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    billing_customer_name: string | null;
    consignor_name: string | null;
    consignee_name: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    packages: string;
    weight_kg: string;
    freight_total: string | null;
    freight_payment_term_label: string | null;
};

type Props = {
    filters: {
        from_station_id: string | null;
        to_station_id: string | null;
    };
    permissions: {
        can_view: boolean;
        can_create_challan: boolean;
        can_view_freight?: boolean;
    };
    rows: PendingRow[];
    totals: {
        count: number;
        packages: string;
        weight_kg: string;
        freight_total: string | null;
    };
    stationOptions: Array<{ id: string; name: string }>;
    urls: {
        index: string;
        create_bilty?: string;
        create_challan: string;
        create_challan_filtered: string;
        loading_report?: string;
        booking_register: string;
    };
};

export default function PartloadPendingLoadingIndex({
    filters,
    permissions,
    rows,
    totals,
    stationOptions,
    urls,
}: Props) {
    const stationFilterOptions = stationOptions.map((station) => ({
        value: station.id,
        label: station.name,
    }));

    return (
        <>
            <Head title="Pending Loading" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Pending Loading"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            {urls.loading_report ? (
                                <IndexHeaderAction
                                    href={urls.loading_report}
                                    icon={FileSearch}
                                >
                                    Loading Report
                                </IndexHeaderAction>
                            ) : null}
                            <IndexHeaderAction
                                href={urls.booking_register}
                                icon={Receipt}
                            >
                                Booking Register
                            </IndexHeaderAction>
                            {urls.create_bilty ? (
                                <IndexHeaderAction
                                    href={urls.create_bilty}
                                    icon={Plus}
                                >
                                    New Partload Bilty
                                </IndexHeaderAction>
                            ) : null}
                            {permissions.can_create_challan ? (
                                <IndexHeaderAction
                                    href={urls.create_challan_filtered}
                                    icon={Plus}
                                    primary
                                >
                                    Create Challan
                                </IndexHeaderAction>
                            ) : null}
                        </div>
                    }
                >
                    <IndexFilterBar
                        onApply={(read) =>
                            router.get(
                                urls.index,
                                {
                                    from_station_id:
                                        read('from_station_id') || undefined,
                                    to_station_id:
                                        read('to_station_id') || undefined,
                                },
                                { preserveState: true },
                            )
                        }
                        onReset={() =>
                            router.get(urls.index, {}, { replace: true })
                        }
                    >
                        <IndexFilterSelect
                            id="from_station_id"
                            label="From Station"
                            emptyLabel="All"
                            options={stationFilterOptions}
                            defaultValue={filters.from_station_id ?? ''}
                            className="sm:w-48"
                        />
                        <IndexFilterSelect
                            id="to_station_id"
                            label="To Station"
                            emptyLabel="All"
                            options={stationFilterOptions}
                            defaultValue={filters.to_station_id ?? ''}
                            className="sm:w-48"
                        />
                    </IndexFilterBar>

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
                            {
                                label: 'Freight',
                                value: formatAmount(totals.freight_total),
                            },
                        ]}
                    />

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[1080px] text-left">
                            <thead>
                                <tr>
                                    <th>Bilty</th>
                                    <th>Date</th>
                                    <th>Customer</th>
                                    <th>Route</th>
                                    <th>Packages</th>
                                    <th>Weight</th>
                                    <th>Term</th>
                                    <th>Freight</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={8}>
                                            <p className="app-index-empty">
                                                No Partload Bilties are pending
                                                loading.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium">
                                                {row.lr_number}
                                            </td>
                                            <td>
                                                {formatDisplayDate(row.lr_date)}
                                            </td>
                                            <td>
                                                {row.billing_customer_name ??
                                                    '—'}
                                            </td>
                                            <td>
                                                {row.from_station_name ?? '—'} →{' '}
                                                {row.to_station_name ?? '—'}
                                            </td>
                                            <td>
                                                {formatQuantity(row.packages)}
                                            </td>
                                            <td>
                                                {formatWeightKg(row.weight_kg)}
                                            </td>
                                            <td>
                                                {row.freight_payment_term_label ??
                                                    '—'}
                                            </td>
                                            <td>
                                                {formatAmount(
                                                    row.freight_total,
                                                )}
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
