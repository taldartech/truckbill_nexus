import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import { PartloadMainChallanCancelDialog } from '@/components/partload/partload-main-challan-dialogs';
import type { ChallanHeaderReview } from '@/components/partload/partload-challan-dialogs';
import { SearchableCombobox } from '@/components/searchable-combobox';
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
import { formatAmount } from '@/lib/display-format';

type MainChallanRow = {
    id: string;
    main_challan_number: string;
    main_challan_date: string | null;
    status: string;
    status_label: string;
    from_station_name: string | null;
    to_station_name: string | null;
    vehicle_registration: string | null;
    driver_name?: string | null;
    challan_count: number;
    total_amount: string | null;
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
        can_create: boolean;
        can_edit?: boolean;
        can_cancel?: boolean;
        can_view_freight?: boolean;
    };
    statusOptions: Array<{ value: string; label: string }>;
    mainChallans: {
        data: MainChallanRow[];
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

export default function PartloadMainChallansIndex({
    filters,
    filterOptions,
    permissions,
    statusOptions,
    mainChallans,
    urls,
}: Props) {
    const [vehicleId, setVehicleId] = useState(filters.vehicle_id ?? '');
    const [fromStationId, setFromStationId] = useState(
        filters.from_station_id ?? '',
    );
    const [status, setStatus] = useState(filters.status ?? '');
    const [cancelRow, setCancelRow] = useState<MainChallanRow | null>(null);
    const [cancelProcessing, setCancelProcessing] = useState(false);
    const [cancelErrors, setCancelErrors] = useState<string[]>([]);

    const statusFilterOptions = useMemo(
        () => [
            { id: '', label: 'All statuses' },
            ...statusOptions.map((option) => ({
                id: option.value,
                label: option.label,
            })),
        ],
        [statusOptions],
    );

    const paginationQuery = {
        status: filters.status || undefined,
        search: filters.search || undefined,
        from_date: filters.from_date || undefined,
        to_date: filters.to_date || undefined,
        vehicle_id: filters.vehicle_id || undefined,
        from_station_id: filters.from_station_id || undefined,
    };

    const cancelHeader: ChallanHeaderReview | null = cancelRow
        ? {
              challanNumber: cancelRow.main_challan_number,
              challanDate: cancelRow.main_challan_date,
              from: cancelRow.from_station_name ?? '',
              to: cancelRow.to_station_name ?? '',
              vehicle: cancelRow.vehicle_registration ?? '—',
              driver: cancelRow.driver_name ?? '—',
          }
        : null;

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
                                    status: status || undefined,
                                    search: val('search') || undefined,
                                    from_date: val('from_date') || undefined,
                                    to_date: val('to_date') || undefined,
                                    vehicle_id: vehicleId || undefined,
                                    from_station_id:
                                        fromStationId || undefined,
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
                        {filterOptions?.stations ? (
                            <div className="min-w-[12rem] space-y-1">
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
                            </div>
                        ) : null}
                        <div className="min-w-[10rem] space-y-1">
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
                                                className="font-medium text-[#2D8CFF] hover:underline"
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
                                                {row.urls.edit &&
                                                permissions.can_edit !==
                                                    false ? (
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
                                                {row.urls.cancel &&
                                                permissions.can_cancel ? (
                                                    <Button
                                                        type="button"
                                                        variant="destructive"
                                                        size="sm"
                                                        onClick={() => {
                                                            setCancelErrors(
                                                                [],
                                                            );
                                                            setCancelRow(row);
                                                        }}
                                                    >
                                                        Cancel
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
                    <div className="px-4 py-3">
                        <TablePagination
                            baseUrl={urls.index}
                            meta={mainChallans.meta}
                            query={paginationQuery}
                        />
                    </div>
                </AppIndexListCard>
            </AppIndexPage>

            {cancelRow && cancelHeader && cancelRow.urls.cancel ? (
                <PartloadMainChallanCancelDialog
                    open={cancelRow !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setCancelRow(null);
                        }
                    }}
                    processing={cancelProcessing}
                    errors={cancelErrors}
                    header={cancelHeader}
                    statusLabel={cancelRow.status_label}
                    challanCount={cancelRow.challan_count}
                    total={cancelRow.total_amount}
                    onConfirm={(remark) =>
                        router.post(
                            cancelRow.urls.cancel!,
                            { cancellation_remark: remark },
                            {
                                preserveScroll: true,
                                onStart: () => setCancelProcessing(true),
                                onFinish: () => setCancelProcessing(false),
                                onSuccess: () => setCancelRow(null),
                                onError: (errors) =>
                                    setCancelErrors([
                                        ...new Set(Object.values(errors)),
                                    ]),
                            },
                        )
                    }
                />
            ) : null}
        </>
    );
}