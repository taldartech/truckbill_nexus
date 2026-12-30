import { Head, Link, router } from '@inertiajs/react';
import { Eye, Pencil, Plus, Printer, Truck } from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import {
    IndexFilterBar,
    IndexFilterField,
} from '@/components/index-filter-bar';
import { IndexHeaderAction } from '@/components/index-header-action';
import {
    SearchableStationSelect,
    type StationSelectOption,
} from '@/components/searchable-station-select';
import {
    SearchableVehicleSelect,
    type VehicleSelectOption,
} from '@/components/searchable-vehicle-select';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';
import { allDatesFlag } from '@/lib/index-filters';

type ChallanRow = {
    id: string;
    challan_number: string;
    challan_date: string | null;
    status: string;
    status_label: string;
    from_station_name: string | null;
    to_station_name: string | null;
    vehicle_registration: string | null;
    driver_name: string | null;
    total_amount: string | null;
    truck_freight?: string | null;
    cash_payment?: string | null;
    can_cancel?: boolean;
    primary_operation?: {
        kind: string;
        label: string;
        url: string;
    } | null;
    urls: {
        show: string;
        edit?: string | null;
        print?: string | null;
        cancel?: string | null;
    };
};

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
        vehicles: VehicleSelectOption[];
        stations: StationSelectOption[];
    };
    permissions: {
        can_view: boolean;
        can_create: boolean;
        can_edit?: boolean;
        can_cancel?: boolean;
        can_view_freight?: boolean;
    };
    statusOptions: Array<{ value: string; label: string }>;
    challans: {
        data: ChallanRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page: number;
        };
    };
    urls: {
        index: string;
        create: string;
        vehicles_options?: string;
    };
};

export default function PartloadChallansIndex({
    filters,
    filterOptions,
    permissions,
    statusOptions,
    challans,
    urls,
}: Props) {
    const [fromStationId, setFromStationId] = useState(
        filters.from_station_id ?? '',
    );
    const [vehicleId, setVehicleId] = useState(filters.vehicle_id ?? '');
    const [status, setStatus] = useState(filters.status ?? '');

    const statusFilterOptions = [
        { id: '', label: 'All statuses' },
        ...statusOptions.map((option) => ({
            id: option.value,
            label: option.label,
        })),
    ];

    const paginationQuery = {
        status: filters.status || undefined,
        search: filters.search || undefined,
        from_date: filters.from_date || undefined,
        to_date: filters.to_date || undefined,
        vehicle_id: filters.vehicle_id || undefined,
        from_station_id: filters.from_station_id || undefined,
        all_dates: allDatesFlag(filters.from_date ?? '', filters.to_date ?? ''),
    };

    return (
        <>
            <Head title="Partload Challans" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Challan Register"
                    toolbar={
                        permissions.can_create ? (
                            <IndexHeaderAction
                                href={urls.create}
                                icon={Plus}
                                primary
                            >
                                Create Challan
                            </IndexHeaderAction>
                        ) : null
                    }
                >
                    <IndexFilterBar
                        onApply={(read) =>
                            router.get(
                                urls.index,
                                {
                                    status: status || undefined,
                                    search: read('search') || undefined,
                                    from_date: read('from_date') || undefined,
                                    to_date: read('to_date') || undefined,
                                    vehicle_id: vehicleId || undefined,
                                    from_station_id: fromStationId || undefined,
                                    all_dates: allDatesFlag(
                                        read('from_date'),
                                        read('to_date'),
                                    ),
                                },
                                { preserveState: true },
                            )
                        }
                        onReset={() =>
                            router.get(urls.index, {}, { replace: true })
                        }
                    >
                        <IndexFilterField label="Search" htmlFor="search">
                            <Input
                                id="search"
                                name="search"
                                defaultValue={filters.search ?? ''}
                                placeholder="Challan#, Vehicle, Driver"
                                className="h-9"
                            />
                        </IndexFilterField>
                        <DateRangeFilterFields
                            fromDefaultValue={filters.from_date ?? ''}
                            toDefaultValue={filters.to_date ?? ''}
                        />
                        {filterOptions?.vehicles ? (
                            <IndexFilterField>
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
                            </IndexFilterField>
                        ) : null}
                        {filterOptions?.stations ? (
                            <IndexFilterField>
                                <SearchableStationSelect
                                    id="from_station_id"
                                    name="from_station_id"
                                    label="From Station"
                                    options={filterOptions.stations}
                                    value={fromStationId}
                                    onValueChange={setFromStationId}
                                    placeholder="All from stations..."
                                    emptyMessage="No stations found."
                                />
                            </IndexFilterField>
                        ) : null}
                        <IndexFilterField>
                            <SearchableCombobox
                                id="status"
                                name="status"
                                label="Status"
                                options={statusFilterOptions}
                                value={status}
                                onValueChange={setStatus}
                                placeholder="All statuses"
                                emptyMessage="No statuses."
                            />
                        </IndexFilterField>
                    </IndexFilterBar>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[960px] text-left">
                            <thead>
                                <tr>
                                    <th>Number</th>
                                    <th>Date</th>
                                    <th>Route</th>
                                    <th>Vehicle & Driver</th>
                                    {permissions.can_view_freight !== false ? (
                                        <th>Total</th>
                                    ) : null}
                                    <th>Status</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {challans.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={
                                                permissions.can_view_freight !==
                                                false
                                                    ? 7
                                                    : 6
                                            }
                                        >
                                            <p className="app-index-empty">
                                                No Challans yet. Consolidate
                                                eligible Partload Bilties to
                                                create one.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    challans.data.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium">
                                                <Link
                                                    href={row.urls.show}
                                                    className="text-[#2D8CFF] hover:underline"
                                                >
                                                    {row.challan_number}
                                                </Link>
                                            </td>
                                            <td>
                                                {formatDisplayDate(
                                                    row.challan_date,
                                                )}
                                            </td>
                                            <td>
                                                {row.from_station_name} →{' '}
                                                {row.to_station_name}
                                            </td>
                                            <td>
                                                {row.vehicle_registration}
                                                {row.driver_name ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        {row.driver_name}
                                                    </div>
                                                ) : null}
                                            </td>
                                            {permissions.can_view_freight !==
                                            false ? (
                                                <td>
                                                    {formatAmount(
                                                        row.total_amount,
                                                    )}
                                                </td>
                                            ) : null}
                                            <td>{row.status_label}</td>
                                            <td className="text-right">
                                                <div className="flex items-center justify-end gap-1">
                                                    {row.primary_operation ? (
                                                        <Button
                                                            asChild
                                                            size="sm"
                                                            className="gap-1.5"
                                                        >
                                                            <Link
                                                                href={
                                                                    row
                                                                        .primary_operation
                                                                        .url
                                                                }
                                                            >
                                                                <Truck
                                                                    className="size-3.5"
                                                                    aria-hidden
                                                                />
                                                                {
                                                                    row
                                                                        .primary_operation
                                                                        .label
                                                                }
                                                            </Link>
                                                        </Button>
                                                    ) : null}
                                                    <AppIconAction
                                                        href={row.urls.show}
                                                        label="View Challan"
                                                        icon={Eye}
                                                        variant="info"
                                                        size="sm"
                                                    />
                                                    {row.urls.print ? (
                                                        <AppIconAction
                                                            href={
                                                                row.urls.print
                                                            }
                                                            label="Print Challan"
                                                            icon={Printer}
                                                            size="sm"
                                                        />
                                                    ) : null}
                                                    {row.urls.edit &&
                                                    permissions.can_edit !==
                                                        false ? (
                                                        <AppIconAction
                                                            href={row.urls.edit}
                                                            label="Edit Challan"
                                                            icon={Pencil}
                                                            size="sm"
                                                        />
                                                    ) : null}
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    <TablePagination
                        baseUrl={urls.index}
                        meta={challans.meta}
                        query={paginationQuery}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
