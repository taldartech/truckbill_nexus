import { Head, router } from '@inertiajs/react';
import { Eye, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import {
    IndexFilterBar,
    IndexFilterField,
} from '@/components/index-filter-bar';
import { IndexHeaderAction } from '@/components/index-header-action';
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
import { Input } from '@/components/ui/input';
import { formatDisplayDate } from '@/lib/dates';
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
                            <IndexHeaderAction
                                href={urls.create}
                                icon={Plus}
                                primary
                            >
                                Create Inward
                            </IndexHeaderAction>
                        ) : null
                    }
                >
                    <IndexFilterBar
                        onApply={(read) =>
                            router.get(
                                urls.index,
                                {
                                    search: read('search') || undefined,
                                    from_date: read('from_date') || undefined,
                                    to_date: read('to_date') || undefined,
                                    from_station_id: fromStationId || undefined,
                                    vehicle_id: vehicleId || undefined,
                                    all_dates: '1',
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
                                placeholder="Inward, Challan, or driver"
                                className="h-9"
                            />
                        </IndexFilterField>
                        <DateRangeFilterFields
                            fromDefaultValue={filters.from_date ?? ''}
                            toDefaultValue={filters.to_date ?? ''}
                        />
                        {filterOptions?.stations ? (
                            <IndexFilterField>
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
                            </IndexFilterField>
                        ) : null}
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
                    </IndexFilterBar>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[1100px] text-left">
                            <thead>
                                <tr>
                                    <th>Reg No.</th>
                                    <th>Date</th>
                                    <th>From → To</th>
                                    <th>Challan No.</th>
                                    <th>Truck No.</th>
                                    <th className="text-right">Total Pkg.</th>
                                    <th className="text-right">
                                        Delivery Freight
                                    </th>
                                    <th className="text-right">
                                        Crossing Freight
                                    </th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {inwards.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={9}>
                                            <p className="app-index-empty">
                                                No Inward Registers found for
                                                this period.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    inwards.data.map((row) => (
                                        <tr key={row.id}>
                                            <td className="font-medium">
                                                {row.inward_number}
                                            </td>
                                            <td>
                                                {formatDisplayDate(
                                                    row.inward_date,
                                                )}
                                            </td>
                                            <td>
                                                {row.from_station_name ?? '—'} →{' '}
                                                {row.to_station_name ?? '—'}
                                            </td>
                                            <td>
                                                {row.challan_number ?? '—'}
                                                {row.challan_date ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        {formatDisplayDate(
                                                            row.challan_date,
                                                        )}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td>
                                                {row.vehicle_registration ??
                                                    '—'}
                                                {row.driver_name ? (
                                                    <div className="text-xs text-muted-foreground">
                                                        {row.driver_name}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="text-right tabular-nums">
                                                {formatQuantity(
                                                    row.total_packages ??
                                                        row.line_count,
                                                )}
                                            </td>
                                            <td className="text-right tabular-nums">
                                                {formatInr(
                                                    row.total_delivery_freight ??
                                                        0,
                                                )}
                                            </td>
                                            <td className="text-right tabular-nums">
                                                {formatInr(
                                                    row.total_crossing_freight ??
                                                        0,
                                                )}
                                            </td>
                                            <td className="text-right">
                                                <div className="flex justify-end gap-1">
                                                    <AppIconAction
                                                        href={row.urls.show}
                                                        label="View Inward"
                                                        icon={Eye}
                                                        variant="info"
                                                        size="sm"
                                                    />
                                                    {permissions.can_create &&
                                                    row.urls.edit ? (
                                                        <AppIconAction
                                                            href={row.urls.edit}
                                                            label="Edit Inward"
                                                            icon={Pencil}
                                                            size="sm"
                                                        />
                                                    ) : null}
                                                    {permissions.can_delete &&
                                                    row.urls.destroy ? (
                                                        <AppIconAction
                                                            label="Delete Inward"
                                                            icon={Trash2}
                                                            variant="destructive"
                                                            size="sm"
                                                            onClick={() => {
                                                                setDeleteErrors(
                                                                    [],
                                                                );
                                                                setDeleteTarget(
                                                                    row,
                                                                );
                                                            }}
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
