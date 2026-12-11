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
import { formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';

type Props = {
    filters: {
        search?: string;
        from_date?: string;
        to_date?: string;
        from_station_id?: string;
        vehicle_id?: string;
    };
    filterOptions?: {
        stations: Array<{ id: string; name: string }>;
        vehicles: Array<{
            id: string;
            label?: string;
            registration_number?: string;
        }>;
    };
    inwards: {
        data: Array<{
            id: string;
            inward_number: string;
            inward_date: string | null;
            challan_number: string | null;
            challan_date?: string | null;
            from_station_name: string | null;
            to_station_name: string | null;
            vehicle_registration: string | null;
            driver_name: string | null;
            total_packages?: string;
            total_delivery_freight?: string;
            total_crossing_freight?: string;
            line_count: number;
            urls: { show: string; edit?: string };
        }>;
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    permissions: { can_create: boolean };
    urls: { index: string; create: string };
};

export default function PartloadInwardsIndex({
    filters,
    filterOptions,
    inwards,
    permissions,
    urls,
}: Props) {
    return (
        <>
            <Head title="Inward Register" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Inward Register"
                    toolbar={
                        permissions.can_create ? (
                            <Button
                                asChild
                                size="sm"
                                className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                            >
                                <Link href={urls.create}>Create Inward</Link>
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
                                    search: val('search') || undefined,
                                    from_date: val('from_date') || undefined,
                                    to_date: val('to_date') || undefined,
                                    from_station_id:
                                        val('from_station_id') || undefined,
                                    vehicle_id: val('vehicle_id') || undefined,
                                    all_dates: '1',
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
                                placeholder="Inward, Challan, or driver"
                                className="h-9 w-52"
                            />
                        </div>
                        <DateRangeFilterFields
                            fromDefaultValue={filters.from_date ?? ''}
                            toDefaultValue={filters.to_date ?? ''}
                        />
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
                        <Button type="submit" variant="outline" className="h-9">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[1100px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Reg No.
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Date
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        From → To
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Challan No.
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Truck No.
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Total Pkg.
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Delivery Freight
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Crossing Freight
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {inwards.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={9}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            No Inward Registers found for this
                                            period.
                                        </td>
                                    </tr>
                                ) : (
                                    inwards.data.map((row) => (
                                        <tr
                                            key={row.id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2 font-medium">
                                                {row.inward_number}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.inward_date ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.from_station_name ?? '—'} →{' '}
                                                {row.to_station_name ?? '—'}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.challan_number ?? '—'}
                                                {row.challan_date ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        {row.challan_date}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.vehicle_registration ??
                                                    '—'}
                                                {row.driver_name ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        {row.driver_name}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatQuantity(
                                                    row.total_packages ??
                                                        row.line_count,
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatInr(
                                                    row.total_delivery_freight ??
                                                        0,
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatInr(
                                                    row.total_crossing_freight ??
                                                        0,
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-right">
                                                <div className="flex justify-end gap-2">
                                                    <Button
                                                        asChild
                                                        variant="outline"
                                                        size="sm"
                                                    >
                                                        <Link
                                                            href={row.urls.show}
                                                        >
                                                            View
                                                        </Link>
                                                    </Button>
                                                    {permissions.can_create &&
                                                    row.urls.edit ? (
                                                        <Button
                                                            asChild
                                                            variant="outline"
                                                            size="sm"
                                                        >
                                                            <Link
                                                                href={
                                                                    row.urls
                                                                        .edit
                                                                }
                                                            >
                                                                Edit
                                                            </Link>
                                                        </Button>
                                                    ) : null}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    <div className="px-4 py-3">
                        <TablePagination
                            baseUrl={urls.index}
                            meta={inwards.meta}
                            query={{
                                search: filters.search || undefined,
                                from_date: filters.from_date || undefined,
                                to_date: filters.to_date || undefined,
                                from_station_id:
                                    filters.from_station_id || undefined,
                                vehicle_id: filters.vehicle_id || undefined,
                                all_dates: '1',
                            }}
                        />
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
