import { Head, Link, router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { ConfirmationErrorSummary } from '@/components/form-confirmation/confirmation-layout';
import {
    SearchableStationSelect,
    type StationSelectOption,
} from '@/components/searchable-station-select';
import {
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatQuantity } from '@/lib/display-format';
import { formatInr } from '@/lib/money';

type InwardRow = {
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
    urls: { show: string; edit?: string; destroy?: string };
};

type Props = {
    filters: {
        search?: string;
        from_date?: string;
        to_date?: string;
        from_station_id?: string;
        vehicle_id?: string;
    };
    filterOptions?: {
        stations: StationSelectOption[];
        vehicles: VehicleSelectOption[];
    };
    inwards: {
        data: InwardRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    permissions: { can_create: boolean; can_delete?: boolean };
    urls: {
        index: string;
        create: string;
        stations_options?: string;
        vehicles_options?: string;
    };
};

export default function PartloadInwardsIndex({
    filters,
    filterOptions,
    inwards,
    permissions,
    urls,
}: Props) {
    const [fromStationId, setFromStationId] = useState(
        filters.from_station_id ?? '',
    );
    const [vehicleId, setVehicleId] = useState(filters.vehicle_id ?? '');
    const [deleteTarget, setDeleteTarget] = useState<InwardRow | null>(null);
    const [deleteProcessing, setDeleteProcessing] = useState(false);
    const [deleteErrors, setDeleteErrors] = useState<string[]>([]);

    const submitDelete = (remark: string) => {
        if (!deleteTarget?.urls.destroy) {
            return;
        }

        router.delete(deleteTarget.urls.destroy, {
            data: { remark },
            preserveScroll: true,
            onStart: () => setDeleteProcessing(true),
            onFinish: () => setDeleteProcessing(false),
            onSuccess: () => setDeleteTarget(null),
            onError: (errors: Record<string, string>) =>
                setDeleteErrors([...new Set(Object.values(errors))]),
        });
    };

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
                                    from_station_id: fromStationId || undefined,
                                    vehicle_id: vehicleId || undefined,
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
                            <div className="min-w-[12rem] space-y-1">
                                <SearchableStationSelect
                                    id="from_station_id"
                                    name="from_station_id"
                                    label="From Station"
                                    options={filterOptions.stations}
                                    searchUrl={urls.stations_options}
                                    value={fromStationId}
                                    onValueChange={setFromStationId}
                                    placeholder="All from stations..."
                                    emptyMessage="No stations found."
                                />
                            </div>
                        ) : null}
                        {filterOptions?.vehicles ? (
                            <div className="min-w-[12rem] space-y-1">
                                <SearchableVehicleSelect
                                    id="vehicle_id"
                                    name="vehicle_id"
                                    label="Vehicle"
                                    options={filterOptions.vehicles}
                                    searchUrl={urls.vehicles_options}
                                    value={vehicleId}
                                    onValueChange={setVehicleId}
                                    emptyMessage="No vehicles found."
                                />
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
                                                    {permissions.can_delete &&
                                                    row.urls.destroy ? (
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            className="text-destructive"
                                                            onClick={() => {
                                                                setDeleteErrors(
                                                                    [],
                                                                );
                                                                setDeleteTarget(
                                                                    row,
                                                                );
                                                            }}
                                                        >
                                                            <Trash2 className="size-3.5" />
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

            <ConfirmationDialog
                open={deleteTarget !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleteTarget(null);
                    }
                }}
                tone="delete"
                size="medium"
                title={
                    deleteTarget
                        ? `Delete Inward ${deleteTarget.inward_number}`
                        : 'Delete Inward'
                }
                description="This inward register will be removed. The audit trail keeps the record and your remark."
                confirmLabel="Delete Inward"
                processing={deleteProcessing}
                reason={{
                    label: 'Delete Remark',
                    placeholder: 'Why is this inward being deleted?',
                }}
                error={
                    deleteErrors.length > 0 ? (
                        <ConfirmationErrorSummary
                            subject="The Inward Register"
                            outcome="deleted"
                            errors={deleteErrors}
                            hint={null}
                        />
                    ) : undefined
                }
                onConfirm={(remark) => submitDelete(remark ?? '')}
            />
        </>
    );
}
