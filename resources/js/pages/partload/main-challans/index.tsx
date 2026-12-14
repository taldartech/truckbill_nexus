import { Head, Link, router } from '@inertiajs/react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type Props = {
    filters: {
        status: string;
        search?: string;
        from_date?: string;
        to_date?: string;
        vehicle_id?: string;
        from_station_id?: string;
    };
    filterOptions?: {
        vehicles: Array<{
            id: string;
            label?: string;
            registration_number?: string;
        }>;
        stations: Array<{ id: string; name: string }>;
    };
    permissions: { can_create: boolean; can_view_freight?: boolean };
    statusOptions: Array<{ value: string; label: string }>;
    mainChallans: {
        data: Array<{
            id: string;
            main_challan_number: string;
            main_challan_date: string | null;
            status_label: string;
            from_station_name: string | null;
            to_station_name: string | null;
            vehicle_registration: string | null;
            driver_name?: string | null;
            challan_count: number;
            total_amount: string | null;
            urls: { show: string; edit?: string | null; print?: string | null };
        }>;
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    urls: { index: string; create: string };
};

export default function PartloadMainChallansIndex({
    filters,
    filterOptions,
    permissions,
    statusOptions,
    mainChallans,
    urls,
}: Props) {
    return (
        <>
            <Head title="Main Challans" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Main Challan Register"
                    toolbar={
                        permissions.can_create ? (
                            <Button
                                asChild
                                size="sm"
                                className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                            >
                                <Link href={urls.create}>Add Main Challan</Link>
                            </Button>
                        ) : null
                    }
                >
                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            const val = (name: string) =>
                                (
                                    form.elements.namedItem(name) as
                                        | HTMLInputElement
                                        | HTMLSelectElement
                                        | null
                                )?.value ?? '';
                            router.get(
                                urls.index,
                                {
                                    status: val('status') || undefined,
                                    search: val('search') || undefined,
                                    from_date: val('from_date') || undefined,
                                    to_date: val('to_date') || undefined,
                                    vehicle_id: val('vehicle_id') || undefined,
                                    from_station_id:
                                        val('from_station_id') || undefined,
                                },
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="space-y-1">
                            <Label htmlFor="search">Search</Label>
                            <Input
                                id="search"
                                name="search"
                                defaultValue={filters.search ?? ''}
                                placeholder="Main Challan#, Vehicle, Driver"
                                className="h-9 w-52"
                            />
                        </div>
                        <DateRangeFilterFields
                            fromLabel="From"
                            toLabel="To"
                            fromDefaultValue={filters.from_date ?? ''}
                            toDefaultValue={filters.to_date ?? ''}
                        />
                        {filterOptions?.vehicles ? (
                            <div className="space-y-1">
                                <Label htmlFor="vehicle_id">Vehicle</Label>
                                <select
                                    id="vehicle_id"
                                    name="vehicle_id"
                                    defaultValue={filters.vehicle_id ?? ''}
                                    className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                >
                                    <option value="">All</option>
                                    {filterOptions.vehicles.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.label ?? v.registration_number}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        {filterOptions?.stations ? (
                            <div className="space-y-1">
                                <Label htmlFor="from_station_id">
                                    From Station
                                </Label>
                                <select
                                    id="from_station_id"
                                    name="from_station_id"
                                    defaultValue={filters.from_station_id ?? ''}
                                    className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                >
                                    <option value="">All</option>
                                    {filterOptions.stations.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="space-y-1">
                            <Label htmlFor="status">Status</Label>
                            <select
                                id="status"
                                name="status"
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                defaultValue={filters.status}
                            >
                                <option value="">All</option>
                                {statusOptions.map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <Button type="submit" variant="outline" className="h-9">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[840px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Number
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Date
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Route
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Vehicle & Driver
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Challans
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Status
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Total
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {mainChallans.data.map((row) => (
                                    <tr
                                        key={row.id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-3 py-2">
                                            <Link
                                                href={row.urls.show}
                                                className="font-medium text-primary hover:underline"
                                            >
                                                {row.main_challan_number}
                                            </Link>
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.main_challan_date}
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.from_station_name} →{' '}
                                            {row.to_station_name}
                                        </td>
                                        <td className="px-3 py-2">
                                            <div className="font-medium">
                                                {row.vehicle_registration ??
                                                    '—'}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {row.driver_name ?? '—'}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.challan_count}
                                        </td>
                                        <td className="px-3 py-2">
                                            {row.status_label}
                                        </td>
                                        <td className="px-3 py-2">
                                            {formatAmount(row.total_amount)}
                                        </td>
                                        <td className="px-3 py-2 text-right">
                                            <div className="flex justify-end gap-1.5">
                                                <Button
                                                    asChild
                                                    variant="outline"
                                                    size="sm"
                                                >
                                                    <Link href={row.urls.show}>
                                                        View
                                                    </Link>
                                                </Button>
                                                {row.urls.edit ? (
                                                    <Button
                                                        asChild
                                                        variant="outline"
                                                        size="sm"
                                                    >
                                                        <Link
                                                            href={row.urls.edit}
                                                        >
                                                            Edit
                                                        </Link>
                                                    </Button>
                                                ) : null}
                                                {row.urls.print ? (
                                                    <Button
                                                        asChild
                                                        variant="outline"
                                                        size="sm"
                                                    >
                                                        <Link
                                                            href={
                                                                row.urls.print
                                                            }
                                                        >
                                                            Print
                                                        </Link>
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                                {mainChallans.data.length === 0 ? (
                                    <tr>
                                        <td
                                            className="px-3 py-6 text-muted-foreground"
                                            colSpan={8}
                                        >
                                            No Main Challans found.
                                        </td>
                                    </tr>
                                ) : null}
                            </tbody>
                        </table>
                    </div>
                    <TablePagination
                        baseUrl={urls.index}
                        meta={mainChallans.meta}
                        query={{
                            status: filters.status || undefined,
                            search: filters.search || undefined,
                            from_date: filters.from_date || undefined,
                            to_date: filters.to_date || undefined,
                            vehicle_id: filters.vehicle_id || undefined,
                            from_station_id:
                                filters.from_station_id || undefined,
                        }}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
