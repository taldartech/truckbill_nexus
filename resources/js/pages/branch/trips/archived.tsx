import { Head, router } from '@inertiajs/react';
import { Eye } from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { DateRangeFilterFields } from '@/components/date-range-filter-fields';
import {
    IndexFilterBar,
    IndexFilterField,
    IndexFilterSelect,
} from '@/components/index-filter-bar';
import { tripTypeLabel } from '@/components/ownfleet/ownfleet-trip-confirmation-shared';
import { TablePagination } from '@/components/table-pagination';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatAmount } from '@/lib/display-format';

type ArchivedTripRow = {
    id: string;
    workflow_context?: 'own_fleet' | 'broker' | 'partload';
    workflow_label?: string;
    lr_number: string | null;
    lr_date: string | null;
    trip_type: string;
    hire_number?: string | null;
    transporter_name?: string | null;
    customer_name?: string | null;
    status: string;
    vehicle_registration: string | null;
    driver_name: string | null;
    substitute_driver_name: string | null;
    from_station_name: string | null;
    to_station_name: string | null;
    departure_at: string | null;
    actual_arrival_at: string | null;
    agreed_freight: string | null;
    total_expenses: string | null;
    trip_profit: string | null;
    deleted_at: string | null;
    deleted_by_name: string | null;
    deletion_reason: string | null;
    show_url: string;
};

type Props = {
    filters: {
        q: string;
        workflow?: string;
        status: string;
        from_date: string;
        to_date: string;
    };
    statusOptions: Array<{ value: string; label: string }>;
    workflowOptions?: Array<{ value: string; label: string }>;
    permissions: {
        can_view_freight: boolean;
        can_filter_workflow?: boolean;
    };
    trips: {
        data: ArchivedTripRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    urls: {
        index: string;
        bilty_register: string;
    };
};

export default function TripsArchivedIndex({
    filters,
    statusOptions,
    workflowOptions = [],
    permissions,
    trips,
    urls,
}: Props) {
    const mayViewFreight = permissions.can_view_freight;
    const canChooseWorkflow =
        permissions.can_filter_workflow === true && workflowOptions.length > 1;
    const columnCount = mayViewFreight ? 8 : 7;

    /** Partload opens this shared register pre-scoped, so Reset returns there. */
    const resetQuery =
        filters.workflow === 'partload' ? { workflow: 'partload' } : {};

    return (
        <>
            <Head title="Archived Bilties" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Archived Bilties"
                    backHref={urls.bilty_register}
                    backLabel="Back to Bilty Register"
                >
                    <IndexFilterBar
                        onApply={(read) =>
                            router.get(
                                urls.index,
                                {
                                    q: read('q').trim() || undefined,
                                    workflow: canChooseWorkflow
                                        ? read('workflow') || undefined
                                        : filters.workflow || undefined,
                                    status: read('status') || undefined,
                                    from_date: read('from_date') || undefined,
                                    to_date: read('to_date') || undefined,
                                },
                                { preserveState: true, replace: true },
                            )
                        }
                        onReset={() =>
                            router.get(urls.index, resetQuery, {
                                replace: true,
                            })
                        }
                    >
                        <IndexFilterField
                            label="Search"
                            htmlFor="archived-trips-q"
                        >
                            <Input
                                id="archived-trips-q"
                                name="q"
                                defaultValue={filters.q}
                                placeholder="Bilty #, truck, party…"
                                className="h-9"
                            />
                        </IndexFilterField>
                        <DateRangeFilterFields
                            fromDefaultValue={filters.from_date}
                            toDefaultValue={filters.to_date}
                        />
                        {canChooseWorkflow ? (
                            <IndexFilterSelect
                                id="archived-trips-workflow"
                                name="workflow"
                                label="Workflow"
                                emptyLabel="All workflows"
                                options={workflowOptions}
                                defaultValue={filters.workflow ?? ''}
                                className="sm:w-36"
                            />
                        ) : null}
                        <IndexFilterSelect
                            id="archived-trips-status"
                            name="status"
                            label="Status"
                            emptyLabel="All statuses"
                            options={statusOptions}
                            defaultValue={filters.status}
                            className="sm:w-36"
                        />
                    </IndexFilterBar>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-full text-left">
                            <thead>
                                <tr>
                                    <th>Trip / Bilty</th>
                                    <th>Truck / Party</th>
                                    <th>Status</th>
                                    <th>Dates</th>
                                    <th>Route</th>
                                    {mayViewFreight ? (
                                        <th>Freight / Cost / Margin</th>
                                    ) : null}
                                    <th>Deleted / Reason</th>
                                    <th className="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {trips.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={columnCount}>
                                            <p className="app-index-empty">
                                                No archived bilties found.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    trips.data.map((row) => (
                                        <tr
                                            key={`${row.workflow_context ?? 'own_fleet'}-${row.id}`}
                                        >
                                            <td className="whitespace-nowrap">
                                                <div className="flex items-center gap-1.5 font-medium text-slate-900">
                                                    <span
                                                        className="max-w-[14rem] truncate"
                                                        title={
                                                            row.lr_number ??
                                                            undefined
                                                        }
                                                    >
                                                        {row.lr_number ?? '—'}
                                                    </span>
                                                    {row.workflow_label ? (
                                                        <Badge
                                                            variant="outline"
                                                            className="px-1.5 py-0 text-[10px] font-medium"
                                                        >
                                                            {row.workflow_label}
                                                        </Badge>
                                                    ) : null}
                                                </div>
                                                <div className="text-xs text-slate-500">
                                                    {row.workflow_context ===
                                                    'broker'
                                                        ? row.hire_number
                                                            ? `Lorry Hire: ${row.hire_number}`
                                                            : 'Broker Entry'
                                                        : row.workflow_context ===
                                                            'partload'
                                                          ? 'Partload Bilty'
                                                          : tripTypeLabel(
                                                                row.trip_type,
                                                            )}
                                                </div>
                                            </td>
                                            <td>
                                                <div className="font-medium">
                                                    {row.workflow_context ===
                                                    'partload'
                                                        ? (row.customer_name ??
                                                          '—')
                                                        : (row.vehicle_registration ??
                                                          '—')}
                                                </div>
                                                {row.workflow_context ===
                                                'broker' ? (
                                                    <>
                                                        {row.transporter_name ? (
                                                            <div className="text-xs text-slate-500">
                                                                Transporter:{' '}
                                                                {
                                                                    row.transporter_name
                                                                }
                                                            </div>
                                                        ) : null}
                                                        {row.customer_name ? (
                                                            <div className="text-xs text-slate-500">
                                                                Customer:{' '}
                                                                {
                                                                    row.customer_name
                                                                }
                                                            </div>
                                                        ) : null}
                                                    </>
                                                ) : row.workflow_context ===
                                                  'partload' ? null : (
                                                    <>
                                                        <div className="text-xs text-slate-500">
                                                            {row.driver_name ??
                                                                '—'}
                                                        </div>
                                                        {row.substitute_driver_name ? (
                                                            <div className="text-xs text-amber-700">
                                                                Substitute:{' '}
                                                                {
                                                                    row.substitute_driver_name
                                                                }
                                                            </div>
                                                        ) : null}
                                                    </>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap">
                                                <WorkspaceStatusBadge
                                                    status={row.status}
                                                />
                                            </td>
                                            <td className="text-xs whitespace-nowrap">
                                                <div>
                                                    {row.departure_at ??
                                                        row.lr_date ??
                                                        '—'}
                                                </div>
                                                {row.actual_arrival_at ? (
                                                    <div className="text-slate-500">
                                                        Arrived:{' '}
                                                        {row.actual_arrival_at}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td className="text-xs">
                                                {row.from_station_name ||
                                                row.to_station_name
                                                    ? `${row.from_station_name ?? '—'} → ${row.to_station_name ?? '—'}`
                                                    : '—'}
                                            </td>
                                            {mayViewFreight ? (
                                                <td className="text-xs whitespace-nowrap tabular-nums">
                                                    <div>
                                                        Freight:{' '}
                                                        {row.agreed_freight !==
                                                        null
                                                            ? formatAmount(
                                                                  row.agreed_freight,
                                                              )
                                                            : '—'}
                                                    </div>
                                                    <div>
                                                        {row.workflow_context ===
                                                        'broker'
                                                            ? 'Hire:'
                                                            : 'Expense:'}{' '}
                                                        {row.total_expenses !==
                                                        null
                                                            ? formatAmount(
                                                                  row.total_expenses,
                                                              )
                                                            : '—'}
                                                    </div>
                                                    <div className="font-medium">
                                                        {row.workflow_context ===
                                                        'broker'
                                                            ? 'Margin:'
                                                            : 'Profit:'}{' '}
                                                        {row.trip_profit !==
                                                        null
                                                            ? formatAmount(
                                                                  row.trip_profit,
                                                              )
                                                            : '—'}
                                                    </div>
                                                </td>
                                            ) : null}
                                            <td className="text-xs">
                                                <div className="whitespace-nowrap">
                                                    {row.deleted_at ?? '—'}
                                                </div>
                                                {row.deleted_by_name ? (
                                                    <div className="text-slate-500">
                                                        by {row.deleted_by_name}
                                                    </div>
                                                ) : null}
                                                {row.deletion_reason ? (
                                                    <div className="max-w-[14rem] truncate text-slate-600">
                                                        {row.deletion_reason}
                                                    </div>
                                                ) : null}
                                            </td>
                                            <td>
                                                <div className="flex justify-center">
                                                    <AppIconAction
                                                        icon={Eye}
                                                        label={
                                                            row.workflow_context ===
                                                            'partload'
                                                                ? 'View Archived Bilty'
                                                                : 'View archived trip'
                                                        }
                                                        href={row.show_url}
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

                    <TablePagination
                        baseUrl={urls.index}
                        meta={trips.meta}
                        query={{
                            q: filters.q || undefined,
                            workflow: filters.workflow || undefined,
                            status: filters.status || undefined,
                            from_date: filters.from_date || undefined,
                            to_date: filters.to_date || undefined,
                        }}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
