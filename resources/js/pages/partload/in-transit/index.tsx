import { Head, router } from '@inertiajs/react';
import { ClipboardList, Eye, Truck } from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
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

type InTransitRow = {
    id: string;
    challan_number: string;
    challan_date: string | null;
    dispatched_at: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    vehicle_registration: string | null;
    driver_name: string | null;
    line_count: number;
    total_packages: string;
    total_weight_kg: string;
    total_amount: string | null;
    show_url: string;
};

type Props = {
    filters: {
        from_station_id: string | null;
        to_station_id: string | null;
    };
    permissions?: {
        can_view_freight?: boolean;
    };
    rows: InTransitRow[];
    totals: {
        count: number;
        packages: string;
        weight_kg: string;
        amount: string | null;
    };
    stationOptions: Array<{ id: string; name: string }>;
    urls: {
        index: string;
        challans: string;
        pending_loading: string;
    };
};

/** Server sends `YYYY-MM-DD HH:mm:ss` already in the application timezone. */
function formatDispatchedAt(row: InTransitRow): string {
    if (!row.dispatched_at) {
        return formatDisplayDate(row.challan_date);
    }

    const [date, time = ''] = row.dispatched_at.split(' ');

    return `${formatDisplayDate(date)} ${time.slice(0, 5)}`.trim();
}

export default function PartloadInTransitIndex({
    filters,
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
            <Head title="In Transit" />
            <AppIndexPage>
                <AppIndexListCard
                    title="In Transit"
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            <IndexHeaderAction
                                href={urls.pending_loading}
                                icon={ClipboardList}
                            >
                                Pending Loading
                            </IndexHeaderAction>
                            <IndexHeaderAction
                                href={urls.challans}
                                icon={Truck}
                            >
                                Challans
                            </IndexHeaderAction>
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
                            { label: 'In Transit', value: totals.count },
                            {
                                label: 'Packages',
                                value: formatQuantity(totals.packages),
                            },
                            {
                                label: 'Weight',
                                value: formatWeightKg(totals.weight_kg),
                            },
                            {
                                label: 'Amount',
                                value: formatAmount(totals.amount),
                            },
                        ]}
                    />

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[1080px] text-left">
                            <thead>
                                <tr>
                                    <th>Challan</th>
                                    <th>In Progress</th>
                                    <th>Route</th>
                                    <th>Vehicle</th>
                                    <th>Lines</th>
                                    <th>Packages</th>
                                    <th>Weight</th>
                                    <th>Amount</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={9}>
                                            <p className="app-index-empty">
                                                No In Progress Challans are in
                                                transit.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium">
                                                {row.challan_number}
                                            </td>
                                            <td>{formatDispatchedAt(row)}</td>
                                            <td>
                                                {row.from_station_name ?? '—'} →{' '}
                                                {row.to_station_name ?? '—'}
                                            </td>
                                            <td>
                                                {row.vehicle_registration ??
                                                    '—'}
                                            </td>
                                            <td>{row.line_count}</td>
                                            <td>
                                                {formatQuantity(
                                                    row.total_packages,
                                                )}
                                            </td>
                                            <td>
                                                {formatWeightKg(
                                                    row.total_weight_kg,
                                                )}
                                            </td>
                                            <td>
                                                {formatAmount(row.total_amount)}
                                            </td>
                                            <td className="text-right">
                                                <div className="flex justify-end gap-1">
                                                    <AppIconAction
                                                        href={row.show_url}
                                                        label="View Challan"
                                                        icon={Eye}
                                                        variant="info"
                                                        size="sm"
                                                    />
                                                </div>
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
