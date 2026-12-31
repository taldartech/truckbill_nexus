import { Head, Link, router } from '@inertiajs/react';
import { Ban, Eye, Pencil, Plus, Printer } from 'lucide-react';
import { useMemo, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import {
    IndexFilterBar,
    IndexFilterField,
} from '@/components/index-filter-bar';
import { IndexHeaderAction } from '@/components/index-header-action';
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
import { Input } from '@/components/ui/input';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';
import { allDatesFlag } from '@/lib/index-filters';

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
        all_dates: allDatesFlag(filters.from_date ?? '', filters.to_date ?? ''),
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
                            <IndexHeaderAction
                                href={urls.create}
                                icon={Plus}
                                primary
                            >
                                Add Main Challan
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
                                placeholder="Main Challan#, Vehicle, Driver"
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
                        <table className="app-index-table min-w-[840px] text-left">
                            <thead>
                                <tr>
                                    <th>Number</th>
                                    <th>Date</th>
                                    <th>Route</th>
                                    <th>Vehicle & Driver</th>
                                    <th>Challans</th>
                                    <th>Status</th>
                                    <th>Total</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {mainChallans.data.map((row) => (
                                    <tr key={row.id}>
                                        <td>
                                            <Link
                                                href={row.urls.show}
                                                className="font-medium text-[#2D8CFF] hover:underline"
                                            >
                                                {row.main_challan_number}
                                            </Link>
                                        </td>
                                        <td>
                                            {formatDisplayDate(
                                                row.main_challan_date,
                                            )}
                                        </td>
                                        <td>
                                            {row.from_station_name} →{' '}
                                            {row.to_station_name}
                                        </td>
                                        <td>
                                            <div className="font-medium">
                                                {row.vehicle_registration ??
                                                    '—'}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {row.driver_name ?? '—'}
                                            </div>
                                        </td>
                                        <td>{row.challan_count}</td>
                                        <td>{row.status_label}</td>
                                        <td>
                                            {formatAmount(row.total_amount)}
                                        </td>
                                        <td className="text-right">
                                            <div className="flex justify-end gap-1">
                                                <AppIconAction
                                                    href={row.urls.show}
                                                    label="View Main Challan"
                                                    icon={Eye}
                                                    variant="info"
                                                    size="sm"
                                                />
                                                {row.urls.print ? (
                                                    <AppIconAction
                                                        href={row.urls.print}
                                                        label="Print Main Challan"
                                                        icon={Printer}
                                                        size="sm"
                                                    />
                                                ) : null}
                                                {row.urls.edit &&
                                                permissions.can_edit !==
                                                    false ? (
                                                    <AppIconAction
                                                        href={row.urls.edit}
                                                        label="Edit Main Challan"
                                                        icon={Pencil}
                                                        size="sm"
                                                    />
                                                ) : null}
                                                {row.urls.cancel &&
                                                permissions.can_cancel ? (
                                                    <AppIconAction
                                                        label="Cancel Main Challan"
                                                        icon={Ban}
                                                        variant="warning"
                                                        size="sm"
                                                        onClick={() => {
                                                            setCancelErrors([]);
                                                            setCancelRow(row);
                                                        }}
                                                    />
                                                ) : null}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                                {mainChallans.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={8}>
                                            <p className="app-index-empty">
                                                No Main Challans found.
                                            </p>
                                        </td>
                                    </tr>
                                ) : null}
                            </tbody>
                        </table>
                    </div>
                    <TablePagination
                        baseUrl={urls.index}
                        meta={mainChallans.meta}
                        query={paginationQuery}
                    />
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
