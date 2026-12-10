import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Eye, Filter, RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { tripTypeLabel } from '@/components/ownfleet/ownfleet-trip-confirmation-shared';
import { TablePagination } from '@/components/table-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
    const [q, setQ] = useState(filters.q);
    const [workflow, setWorkflow] = useState(filters.workflow ?? '');
    const [status, setStatus] = useState(filters.status);
    const [fromDate, setFromDate] = useState(filters.from_date);
    const [toDate, setToDate] = useState(filters.to_date);

    const mayViewFreight = permissions.can_view_freight;
    const canFilterWorkflow = permissions.can_filter_workflow === true;
    const columnCount = mayViewFreight ? 8 : 7;

    const applyFilters = (event: React.FormEvent) => {
        event.preventDefault();
        router.get(
            urls.index,
            {
                q: q.trim() || undefined,
                workflow: workflow || undefined,
                status: status || undefined,
                from_date: fromDate || undefined,
                to_date: toDate || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const resetFilters = () => {
        setQ('');
        setWorkflow('');
        setStatus('');
        setFromDate('');
        setToDate('');
        router.get(urls.index, {}, { preserveState: true, replace: true });
    };

    return (
        <>
            <Head title="Archived Bilties" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Archived Bilties"
                    toolbar={
                        <Link
                            href={urls.bilty_register}
                            className="app-index-header-btn gap-1.5"
                        >
                            <ArrowLeft className="size-3.5" aria-hidden />
                            Back to Bilty Register
                        </Link>
                    }
                >
                    <AppIndexFilters
                        onSubmit={applyFilters}
                        className="grid grid-cols-2 items-end gap-2 sm:flex sm:flex-wrap"
                    >
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[12rem]">
                            <Label
                                htmlFor="archived-trips-q"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                Search
                            </Label>
                            <Input
                                id="archived-trips-q"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                placeholder="Bilty #, truck, party…"
                                className="h-8 text-xs"
                            />
                        </div>
                        {canFilterWorkflow && workflowOptions.length > 1 ? (
                            <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[8rem]">
                                <Label
                                    htmlFor="archived-trips-workflow"
                                    className="text-[11px] font-semibold text-slate-600"
                                >
                                    Workflow
                                </Label>
                                <select
                                    id="archived-trips-workflow"
                                    value={workflow}
                                    onChange={(e) =>
                                        setWorkflow(e.target.value)
                                    }
                                    className="block h-8 w-full rounded-md border border-input bg-background px-2 text-xs"
                                >
                                    <option value="">All workflows</option>
                                    {workflowOptions.map((option) => (
                                        <option
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        ) : null}
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[8.5rem]">
                            <Label
                                htmlFor="archived-trips-status"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                Status
                            </Label>
                            <select
                                id="archived-trips-status"
                                value={status}
                                onChange={(e) => setStatus(e.target.value)}
                                className="block h-8 w-full rounded-md border border-input bg-background px-2 text-xs"
                            >
                                <option value="">All statuses</option>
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
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto">
                            <Label
                                htmlFor="archived-trips-from"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                From Date
                            </Label>
                            <Input
                                id="archived-trips-from"
                                type="date"
                                value={fromDate}
                                onChange={(e) => setFromDate(e.target.value)}
                                className="h-8 text-xs"
                            />
                        </div>
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto">
                            <Label
                                htmlFor="archived-trips-to"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                To Date
                            </Label>
                            <Input
                                id="archived-trips-to"
                                type="date"
                                value={toDate}
                                onChange={(e) => setToDate(e.target.value)}
                                className="h-8 text-xs"
                            />
                        </div>
                        <div className="col-span-2 flex items-center gap-2 sm:col-span-1">
                            <Button
                                type="submit"
                                size="sm"
                                className="h-8 gap-1.5 bg-[#2FB36F] text-white hover:bg-[#279960]"
                            >
                                <Filter className="size-3.5" aria-hidden />
                                Filter
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={resetFilters}
                                className="h-8 gap-1.5"
                            >
                                <RotateCcw className="size-3.5" aria-hidden />
                                Reset
                            </Button>
                        </div>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-full">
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
                                                    <span>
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
                                                        label="View archived trip"
                                                        href={row.show_url}
                                                        variant="info"
                                                    />
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="border-t border-[#e5e7eb] px-4 py-3">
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
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
