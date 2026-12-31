import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Archive,
    ArrowDown,
    ArrowRightLeft,
    ArrowUp,
    ArrowUpDown,
    Ban,
    Eye,
    Link2,
    Pencil,
    Plus,
    Printer,
    Receipt,
    RotateCcw,
    Trash2,
    Truck,
    Wallet,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { formatAmount, formatKgAsMt, formatRate } from '@/lib/display-format';
import { formatDisplayDate } from '@/lib/dates';
import { workflowContextLabel } from '@/lib/workflow-context-label';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    BiltyRemovalDialog,
    BiltyStatusChangeDialog,
    type BiltyActionSubject,
} from '@/components/lorry-receipts/bilty-action-dialogs';

type PrimaryOperation = {
    label: string;
    url: string;
    kind: string;
    expenses_url?: string;
    change_status_url?: string;
    next_status?: string | null;
    default_starting_odometer?: string | null;
    starting_odometer?: string | null;
    start_at?: string | null;
    departure_at?: string | null;
    expected_end_at?: string | null;
    expected_distance?: string | null;
    has_pod?: boolean;
    pod_count?: number;
    invoice_create_url?: string | null;
    invoice_show_url?: string | null;
    invoice_number?: string | null;
};

type LrRow = {
    id: string;
    lr_number: string;
    lr_date: string | null;
    workflow_context: string;
    status: string;
    status_label?: string;
    from_text: string | null;
    to_text: string | null;
    loading_station: string | null;
    unloading_station: string | null;
    vehicle_registration: string | null;
    vehicle_ownership_label: string | null;
    trip_id?: string | null;
    trip_type?: string | null;
    trip_type_label?: string | null;
    trip_sequence_no?: number | null;
    trip_pickup_code?: string | null;
    trip_drop_code?: string | null;
    billing_customer_name: string | null;
    charged_weight_total: string;
    freight_rate?: string | null;
    freight_total: string | null;
    primary_operation?: PrimaryOperation | null;
    show_url: string;
    edit_url?: string | null;
    cancel_url?: string | null;
    print_url?: string;
    destroy_url?: string | null;
    consignor_name: string | null;
    consignee_name: string | null;
    linked_group?: {
        id: string;
        group_number: string;
        show_url: string;
    } | null;
};

type Option = { value: string; label: string };

type SortField =
    | 'lr_date'
    | 'lr_number'
    | 'customer_name'
    | 'consignor_name'
    | 'consignee_name'
    | 'vehicle_registration'
    | 'charged_weight_total'
    | 'freight_rate'
    | 'freight_total';

type SortDirection = 'asc' | 'desc';

type CreateAction =
    | {
          mode: 'direct';
          label: string;
          url: string;
      }
    | {
          mode: 'blocked';
          label: string;
          reason: string;
      };

type Props = {
    filters: {
        q?: string;
        lr_number?: string;
        customer_party_id?: string;
        transporter_party_id?: string;
        vehicle_id?: string;
        status: string;
        workflow_context?: string;
        ownership?: string;
        without_lorry_hire?: string;
        from_date?: string;
        to_date?: string;
        consignor_party_id?: string;
        consignee_party_id?: string;
        sort_by?: string;
        sort_dir?: string;
    };
    filterOptions?: {
        customers: Option[];
        transporters: Option[];
        vehicles: Option[];
    };
    permissions: {
        can_create: boolean;
        can_edit?: boolean;
        can_view_freight?: boolean;
        can_delete?: boolean;
    };
    statusOptions: Option[];
    contextOptions: Option[];
    createAction: CreateAction | null;
    linkedCreateUrl?: string | null;
    lorryReceipts: {
        data: LrRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    urls: { index: string; create: string; archived_trips?: string | null };
};

const filterControlClass =
    'block h-8 w-full min-w-0 rounded-md border border-input bg-background px-2 text-xs sm:min-w-[8rem]';

const DESC_DEFAULT_SORT_FIELDS = new Set<SortField>([
    'lr_date',
    'charged_weight_total',
    'freight_rate',
    'freight_total',
]);

function SortableHeader({
    label,
    sortKey,
    activeSortBy,
    activeSortDir,
    onSort,
    align = 'left',
}: {
    label: ReactNode;
    sortKey: SortField;
    activeSortBy: string;
    activeSortDir: SortDirection;
    onSort: (key: SortField) => void;
    align?: 'left' | 'right' | 'center';
}) {
    const isActive = activeSortBy === sortKey;
    const ariaSort = isActive
        ? activeSortDir === 'asc'
            ? 'ascending'
            : 'descending'
        : 'none';
    const alignClass =
        align === 'right'
            ? 'justify-end text-right'
            : align === 'center'
              ? 'justify-center text-center'
              : 'justify-start text-left';

    return (
        <th aria-sort={ariaSort} className="align-middle">
            <button
                type="button"
                onClick={() => onSort(sortKey)}
                className={`group inline-flex w-full cursor-pointer items-center gap-1 font-bold text-slate-700 transition-colors hover:text-[#23965c] ${alignClass}`}
            >
                <span className="leading-tight">{label}</span>
                {isActive ? (
                    activeSortDir === 'asc' ? (
                        <ArrowUp
                            className="size-3.5 shrink-0 text-[#23965c]"
                            aria-hidden
                        />
                    ) : (
                        <ArrowDown
                            className="size-3.5 shrink-0 text-[#23965c]"
                            aria-hidden
                        />
                    )
                ) : (
                    <ArrowUpDown
                        className="size-3 shrink-0 opacity-40 transition-opacity group-hover:opacity-90"
                        aria-hidden
                    />
                )}
            </button>
        </th>
    );
}

function CreateBiltyAction({ action }: { action: CreateAction }) {
    if (action.mode === 'blocked') {
        return (
            <p className="max-w-xs text-right text-xs text-white/90">
                {action.reason}
            </p>
        );
    }

    return (
        <Link
            href={action.url}
            data-testid="create-lr-direct"
            className="app-index-header-btn gap-1.5"
        >
            <Plus className="size-3.5" aria-hidden />
            Add New Good Receipt (Bilty)
        </Link>
    );
}

function nextStatusLabel(status: string | null | undefined): string {
    if (status === 'in_progress') {
        return 'In Progress';
    }
    if (status === 'delivered') {
        return 'Delivered';
    }

    return status ?? '';
}

export default function LorryReceiptsIndex({
    filters,
    filterOptions,
    permissions,
    statusOptions,
    contextOptions,
    createAction,
    linkedCreateUrl,
    lorryReceipts,
    urls,
}: Props) {
    const { flash } = usePage().props as {
        flash?: { success?: string; info?: string };
    };
    const [lrNumber, setLrNumber] = useState(filters.lr_number ?? '');
    const [customerPartyId, setCustomerPartyId] = useState(
        filters.customer_party_id ?? '',
    );
    const [transporterPartyId, setTransporterPartyId] = useState(
        filters.transporter_party_id ?? '',
    );
    const [vehicleId, setVehicleId] = useState(filters.vehicle_id ?? '');
    const [status, setStatus] = useState(filters.status);
    const [workflowContext, setWorkflowContext] = useState(
        filters.workflow_context ?? '',
    );
    const [ownership, setOwnership] = useState(filters.ownership ?? '');
    const [withoutLorryHire, setWithoutLorryHire] = useState(
        filters.without_lorry_hire === '1',
    );
    const [fromDate, setFromDate] = useState(filters.from_date ?? '');
    const [toDate, setToDate] = useState(filters.to_date ?? '');
    const [deleteTarget, setDeleteTarget] = useState<LrRow | null>(null);
    const [cancelTarget, setCancelTarget] = useState<LrRow | null>(null);
    const [statusTarget, setStatusTarget] = useState<LrRow | null>(null);

    const activeSortBy = filters.sort_by || 'lr_date';
    const activeSortDir: SortDirection =
        filters.sort_dir === 'asc' ? 'asc' : 'desc';
    const mayViewFreight = permissions.can_view_freight !== false;
    const mayEdit = permissions.can_edit !== false;
    const columnCount = mayViewFreight ? 10 : 8;

    const currentQuery = (
        overrides: Partial<Record<string, string | undefined>> = {},
    ) => ({
        lr_number: lrNumber || undefined,
        customer_party_id: customerPartyId || undefined,
        transporter_party_id: transporterPartyId || undefined,
        vehicle_id: vehicleId || undefined,
        status: status || undefined,
        workflow_context: workflowContext || undefined,
        ownership: ownership || undefined,
        without_lorry_hire: withoutLorryHire ? '1' : undefined,
        from_date: fromDate || undefined,
        to_date: toDate || undefined,
        sort_by: activeSortBy,
        sort_dir: activeSortDir,
        ...overrides,
    });

    const applyFilters = (event: React.FormEvent) => {
        event.preventDefault();
        router.get(urls.index, currentQuery(), { preserveState: true });
    };

    const handleSort = (field: SortField) => {
        const nextDir: SortDirection =
            activeSortBy === field
                ? activeSortDir === 'asc'
                    ? 'desc'
                    : 'asc'
                : DESC_DEFAULT_SORT_FIELDS.has(field)
                  ? 'desc'
                  : 'asc';

        router.get(
            urls.index,
            {
                lr_number: filters.lr_number || undefined,
                customer_party_id: filters.customer_party_id || undefined,
                transporter_party_id: filters.transporter_party_id || undefined,
                vehicle_id: filters.vehicle_id || undefined,
                status: filters.status || undefined,
                workflow_context: filters.workflow_context || undefined,
                ownership: filters.ownership || undefined,
                without_lorry_hire:
                    filters.without_lorry_hire === '1' ? '1' : undefined,
                from_date: filters.from_date || undefined,
                to_date: filters.to_date || undefined,
                sort_by: field,
                sort_dir: nextDir,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const resetFilters = () => {
        setLrNumber('');
        setCustomerPartyId('');
        setTransporterPartyId('');
        setVehicleId('');
        setStatus('');
        setWorkflowContext('');
        setOwnership('');
        setWithoutLorryHire(false);
        setFromDate('');
        setToDate('');
        router.get(urls.index, {}, { preserveState: true });
    };

    const actionSubject = (row: LrRow): BiltyActionSubject => ({
        lrNumber: row.lr_number,
        lrDate: row.lr_date,
        workflow: workflowContextLabel(row.workflow_context),
        isOwnFleet: row.workflow_context === 'own_fleet',
        customer: row.billing_customer_name,
        from: row.loading_station ?? row.from_text,
        to: row.unloading_station ?? row.to_text,
        vehicle: row.vehicle_registration,
        statusLabel: row.status_label ?? row.status,
        freightTotal: mayViewFreight ? row.freight_total : null,
        linkedGroupNumber: row.linked_group?.group_number ?? null,
    });

    const toolbar = (
        <div className="flex max-w-full min-w-0 flex-wrap items-center gap-1.5 sm:gap-2">
            {permissions.can_create && createAction ? (
                <CreateBiltyAction action={createAction} />
            ) : null}
            {permissions.can_create && linkedCreateUrl ? (
                <Link
                    href={linkedCreateUrl}
                    data-testid="create-linked-bilty"
                    className="app-index-header-btn gap-1.5"
                >
                    <Link2 className="size-3.5" aria-hidden />
                    Add Linked Bilty
                </Link>
            ) : null}
            {urls.archived_trips ? (
                <Link
                    href={urls.archived_trips}
                    data-testid="archived-trips-link"
                    className="app-index-header-btn gap-1.5"
                >
                    <Archive className="size-3.5" aria-hidden />
                    Archived Bilties
                </Link>
            ) : null}
        </div>
    );

    return (
        <>
            <Head title="Bilty Register" />
            <AppIndexPage>
                <AppIndexListCard title="Bilty Register" toolbar={toolbar}>
                    {flash?.success ? (
                        <p className="border-b border-[#e5e7eb] bg-emerald-50 px-4 py-2 text-sm text-emerald-800">
                            {flash.success}
                        </p>
                    ) : null}
                    {flash?.info ? (
                        <p className="border-b border-[#e5e7eb] bg-slate-50 px-4 py-2 text-sm text-slate-600">
                            {flash.info}
                        </p>
                    ) : null}

                    <AppIndexFilters
                        onSubmit={applyFilters}
                        className="grid grid-cols-2 items-end gap-2 sm:flex sm:flex-wrap"
                    >
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[8.5rem]">
                            <Label
                                htmlFor="lr-number-filter"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                Bilty Number
                            </Label>
                            <Input
                                id="lr-number-filter"
                                value={lrNumber}
                                onChange={(e) => setLrNumber(e.target.value)}
                                placeholder="Bilty No…"
                                className="h-8 text-xs"
                            />
                        </div>
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[9.5rem]">
                            <Label
                                htmlFor="lr-customer-filter"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                Customer
                            </Label>
                            <select
                                id="lr-customer-filter"
                                className={filterControlClass}
                                value={customerPartyId}
                                onChange={(e) =>
                                    setCustomerPartyId(e.target.value)
                                }
                            >
                                <option value="">All Customers</option>
                                {(filterOptions?.customers ?? []).map((c) => (
                                    <option key={c.value} value={c.value}>
                                        {c.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[9.5rem]">
                            <Label
                                htmlFor="lr-transporter-filter"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                Transporter
                            </Label>
                            <select
                                id="lr-transporter-filter"
                                className={filterControlClass}
                                value={transporterPartyId}
                                onChange={(e) =>
                                    setTransporterPartyId(e.target.value)
                                }
                            >
                                <option value="">All Transporters</option>
                                {(filterOptions?.transporters ?? []).map(
                                    (t) => (
                                        <option key={t.value} value={t.value}>
                                            {t.label}
                                        </option>
                                    ),
                                )}
                            </select>
                        </div>
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[8.5rem]">
                            <Label
                                htmlFor="lr-truck-filter"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                Truck
                            </Label>
                            <select
                                id="lr-truck-filter"
                                className={filterControlClass}
                                value={vehicleId}
                                onChange={(e) => setVehicleId(e.target.value)}
                            >
                                <option value="">All Trucks</option>
                                {(filterOptions?.vehicles ?? []).map((v) => (
                                    <option key={v.value} value={v.value}>
                                        {v.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {contextOptions.length > 0 ? (
                            <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[7.5rem]">
                                <Label
                                    htmlFor="lr-workflow"
                                    className="text-[11px] font-semibold text-slate-600"
                                >
                                    Workflow
                                </Label>
                                <select
                                    id="lr-workflow"
                                    className={filterControlClass}
                                    value={workflowContext}
                                    onChange={(e) =>
                                        setWorkflowContext(e.target.value)
                                    }
                                >
                                    <option value="">All</option>
                                    {contextOptions.map((option) => (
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
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[7.5rem]">
                            <Label
                                htmlFor="lr-ownership"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                Ownership
                            </Label>
                            <select
                                id="lr-ownership"
                                className={filterControlClass}
                                value={ownership}
                                onChange={(e) => setOwnership(e.target.value)}
                            >
                                <option value="">All</option>
                                <option value="own">Own</option>
                                <option value="market">Market</option>
                            </select>
                        </div>
                        <div className="flex min-w-0 flex-col gap-1 sm:w-auto sm:min-w-[7.5rem]">
                            <Label
                                htmlFor="lr-status"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                Status
                            </Label>
                            <select
                                id="lr-status"
                                className={filterControlClass}
                                value={status}
                                onChange={(e) => setStatus(e.target.value)}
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
                        <label
                            htmlFor="lr-awaiting-hire"
                            className="flex min-w-0 items-end gap-2 pb-1 text-[11px] font-semibold text-slate-600 sm:w-auto"
                        >
                            <input
                                id="lr-awaiting-hire"
                                type="checkbox"
                                className="size-3.5 rounded border-slate-300"
                                checked={withoutLorryHire}
                                onChange={(e) =>
                                    setWithoutLorryHire(e.target.checked)
                                }
                            />
                            Awaiting hire
                        </label>
                        <div className="flex max-w-full min-w-56 flex-[1_1_14rem] flex-col gap-1 sm:max-w-[14rem] sm:flex-none">
                            <Label
                                htmlFor="lr-from-date"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                From
                            </Label>
                            <Input
                                id="lr-from-date"
                                type="date"
                                value={fromDate}
                                onChange={(e) => setFromDate(e.target.value)}
                                className="h-8 w-full text-xs"
                            />
                        </div>
                        <div className="flex max-w-full min-w-56 flex-[1_1_14rem] flex-col gap-1 sm:max-w-[14rem] sm:flex-none">
                            <Label
                                htmlFor="lr-to-date"
                                className="text-[11px] font-semibold text-slate-600"
                            >
                                To
                            </Label>
                            <Input
                                id="lr-to-date"
                                type="date"
                                value={toDate}
                                onChange={(e) => setToDate(e.target.value)}
                                className="h-8 w-full text-xs"
                            />
                        </div>
                        <div className="flex flex-wrap items-center gap-1.5">
                            <Button
                                type="submit"
                                size="sm"
                                className="h-8 bg-[#2FB36F] px-3 text-xs text-white hover:bg-[#279960]"
                            >
                                Apply
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-8 gap-1 px-2.5 text-xs"
                                onClick={resetFilters}
                            >
                                <RotateCcw className="size-3.5" aria-hidden />
                                Reset
                            </Button>
                        </div>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="app-index-table w-full text-[12px] [&_td]:px-2! [&_th]:px-2!">
                            <thead>
                                <tr>
                                    <SortableHeader
                                        label="GR Date"
                                        sortKey="lr_date"
                                        activeSortBy={activeSortBy}
                                        activeSortDir={activeSortDir}
                                        onSort={handleSort}
                                    />
                                    <SortableHeader
                                        label="Bilty Number"
                                        sortKey="lr_number"
                                        activeSortBy={activeSortBy}
                                        activeSortDir={activeSortDir}
                                        onSort={handleSort}
                                    />
                                    <SortableHeader
                                        label="Customer"
                                        sortKey="customer_name"
                                        activeSortBy={activeSortBy}
                                        activeSortDir={activeSortDir}
                                        onSort={handleSort}
                                    />
                                    <SortableHeader
                                        label={
                                            <>
                                                Consignor
                                                <br />
                                                <span className="text-[10px] font-normal text-slate-500">
                                                    From
                                                </span>
                                            </>
                                        }
                                        sortKey="consignor_name"
                                        activeSortBy={activeSortBy}
                                        activeSortDir={activeSortDir}
                                        onSort={handleSort}
                                    />
                                    <SortableHeader
                                        label={
                                            <>
                                                Consignee
                                                <br />
                                                <span className="text-[10px] font-normal text-slate-500">
                                                    To
                                                </span>
                                            </>
                                        }
                                        sortKey="consignee_name"
                                        activeSortBy={activeSortBy}
                                        activeSortDir={activeSortDir}
                                        onSort={handleSort}
                                    />
                                    <SortableHeader
                                        label="Truck"
                                        sortKey="vehicle_registration"
                                        activeSortBy={activeSortBy}
                                        activeSortDir={activeSortDir}
                                        onSort={handleSort}
                                    />
                                    <SortableHeader
                                        label="Weight"
                                        sortKey="charged_weight_total"
                                        activeSortBy={activeSortBy}
                                        activeSortDir={activeSortDir}
                                        onSort={handleSort}
                                        align="right"
                                    />
                                    {mayViewFreight ? (
                                        <SortableHeader
                                            label="Rate"
                                            sortKey="freight_rate"
                                            activeSortBy={activeSortBy}
                                            activeSortDir={activeSortDir}
                                            onSort={handleSort}
                                            align="right"
                                        />
                                    ) : null}
                                    {mayViewFreight ? (
                                        <SortableHeader
                                            label="Amount"
                                            sortKey="freight_total"
                                            activeSortBy={activeSortBy}
                                            activeSortDir={activeSortDir}
                                            onSort={handleSort}
                                            align="right"
                                        />
                                    ) : null}
                                    <th className="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {lorryReceipts.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={columnCount}>
                                            <p className="app-index-empty">
                                                No bilties found. Create a bilty
                                                or adjust filters.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    lorryReceipts.data.map((row) => {
                                        const printUrl =
                                            row.print_url ??
                                            `${row.show_url}/print`;
                                        const op = row.primary_operation;
                                        const showEdit =
                                            mayEdit &&
                                            row.status === 'pending' &&
                                            Boolean(row.edit_url);
                                        const statusText =
                                            row.status_label ??
                                            row.status
                                                .replaceAll('_', ' ')
                                                .replace(/\b\w/g, (c) =>
                                                    c.toUpperCase(),
                                                );
                                        const fromStation =
                                            row.loading_station ??
                                            row.from_text ??
                                            '—';
                                        const toStation =
                                            row.unloading_station ??
                                            row.to_text ??
                                            '—';

                                        return (
                                            <tr key={row.id}>
                                                <td className="whitespace-nowrap">
                                                    {formatDisplayDate(
                                                        row.lr_date,
                                                    )}
                                                </td>
                                                <td className="whitespace-nowrap">
                                                    <div className="flex flex-col items-start gap-0.5">
                                                        <div className="font-medium text-slate-900">
                                                            {row.lr_number}
                                                        </div>
                                                        <div className="flex flex-wrap items-center gap-0.5">
                                                            <span className="rounded border border-slate-200 bg-white px-1 py-0 text-[10px] font-medium text-slate-700">
                                                                {statusText}
                                                            </span>
                                                            {row.vehicle_ownership_label ? (
                                                                <span className="rounded border border-slate-200 bg-slate-50 px-1 py-0 text-[10px] font-medium text-slate-700">
                                                                    {
                                                                        row.vehicle_ownership_label
                                                                    }
                                                                </span>
                                                            ) : null}
                                                            {row.trip_type_label ? (
                                                                <span
                                                                    className="rounded border border-sky-200 bg-sky-50 px-1 py-0 text-[10px] font-medium text-sky-800"
                                                                    data-testid="lr-trip-type-badge"
                                                                >
                                                                    {
                                                                        row.trip_type_label
                                                                    }
                                                                </span>
                                                            ) : null}
                                                            {row.trip_type ===
                                                                'round_trip' &&
                                                            row.trip_sequence_no ===
                                                                2 ? (
                                                                <span
                                                                    className="rounded border border-indigo-200 bg-indigo-50 px-1 py-0 text-[10px] font-medium text-indigo-800"
                                                                    title="Return-leg Bilty on the same Round Trip"
                                                                    data-testid="lr-return-leg-badge"
                                                                >
                                                                    Return
                                                                </span>
                                                            ) : null}
                                                            {row.trip_pickup_code &&
                                                            row.trip_drop_code ? (
                                                                <span
                                                                    className="rounded border border-indigo-200 bg-indigo-50 px-1 py-0 text-[10px] font-medium text-indigo-800"
                                                                    title="Multi-Point Trip allocation"
                                                                >
                                                                    {
                                                                        row.trip_pickup_code
                                                                    }
                                                                    →
                                                                    {
                                                                        row.trip_drop_code
                                                                    }
                                                                </span>
                                                            ) : null}
                                                            {row.linked_group ? (
                                                                <Link
                                                                    href={
                                                                        row
                                                                            .linked_group
                                                                            .show_url
                                                                    }
                                                                    data-testid="lr-linked-badge"
                                                                    className="inline-flex items-center gap-0.5 rounded border border-[#bae6fd] bg-[#f0f9ff] px-1 py-0 text-[10px] font-semibold text-[#0369a1] hover:underline"
                                                                    title={`Linked Bilty ${row.linked_group.group_number}`}
                                                                >
                                                                    <Link2
                                                                        className="size-2.5"
                                                                        aria-hidden
                                                                    />
                                                                    Linked{' '}
                                                                    {
                                                                        row
                                                                            .linked_group
                                                                            .group_number
                                                                    }
                                                                </Link>
                                                            ) : null}
                                                        </div>
                                                    </div>
                                                </td>
                                                <td
                                                    title={
                                                        row.billing_customer_name ??
                                                        undefined
                                                    }
                                                >
                                                    <div className="max-w-[7.5rem] truncate">
                                                        {row.billing_customer_name ??
                                                            '—'}
                                                    </div>
                                                </td>
                                                <td
                                                    title={`${row.consignor_name ?? '—'} — ${fromStation}`}
                                                >
                                                    <div className="max-w-[8rem] leading-tight">
                                                        <div className="truncate font-medium text-slate-900">
                                                            {row.consignor_name ??
                                                                '—'}
                                                        </div>
                                                        <div className="truncate text-[11px] text-slate-500">
                                                            {fromStation}
                                                        </div>
                                                    </div>
                                                </td>
                                                <td
                                                    title={`${row.consignee_name ?? '—'} — ${toStation}`}
                                                >
                                                    <div className="max-w-[8rem] leading-tight">
                                                        <div className="truncate font-medium text-slate-900">
                                                            {row.consignee_name ??
                                                                '—'}
                                                        </div>
                                                        <div className="truncate text-[11px] text-slate-500">
                                                            {toStation}
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className="whitespace-nowrap">
                                                    <div className="max-w-[6.75rem] truncate">
                                                        {row.vehicle_registration ??
                                                            '—'}
                                                    </div>
                                                </td>
                                                <td className="text-right whitespace-nowrap tabular-nums">
                                                    {formatKgAsMt(
                                                        row.charged_weight_total,
                                                    )}
                                                </td>
                                                {mayViewFreight ? (
                                                    <td className="text-right whitespace-nowrap tabular-nums">
                                                        {formatRate(
                                                            row.freight_rate,
                                                        )}
                                                    </td>
                                                ) : null}
                                                {mayViewFreight ? (
                                                    <td className="text-right whitespace-nowrap tabular-nums">
                                                        {formatAmount(
                                                            row.freight_total,
                                                        )}
                                                    </td>
                                                ) : null}
                                                <td className="whitespace-nowrap">
                                                    <div className="flex flex-nowrap items-center justify-center gap-0.5 [&_a]:size-7 [&_button]:size-7">
                                                        <AppIconAction
                                                            icon={Eye}
                                                            label={`View Bilty ${row.lr_number}`}
                                                            href={row.show_url}
                                                            variant="info"
                                                            size="sm"
                                                        />
                                                        {showEdit &&
                                                        row.edit_url ? (
                                                            <AppIconAction
                                                                icon={Pencil}
                                                                label={`Edit Bilty ${row.lr_number}`}
                                                                href={
                                                                    row.edit_url
                                                                }
                                                                variant="outline"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                        {op?.kind ===
                                                            'manage_expenses' &&
                                                        op.change_status_url &&
                                                        op.next_status ? (
                                                            <AppIconAction
                                                                icon={
                                                                    ArrowRightLeft
                                                                }
                                                                label={`Change Status to ${nextStatusLabel(op.next_status)}`}
                                                                onClick={() =>
                                                                    setStatusTarget(
                                                                        row,
                                                                    )
                                                                }
                                                                variant="primary"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                        {op?.kind ===
                                                            'manage_expenses' &&
                                                        op.expenses_url ? (
                                                            <AppIconAction
                                                                icon={Wallet}
                                                                label="Manage Expenses"
                                                                href={
                                                                    op.expenses_url
                                                                }
                                                                variant="outline"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                        {op?.kind ===
                                                            'manage_expenses' &&
                                                        op.invoice_create_url ? (
                                                            <AppIconAction
                                                                icon={Receipt}
                                                                label="Create Invoice"
                                                                href={
                                                                    op.invoice_create_url
                                                                }
                                                                variant="primary"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                        {op?.kind ===
                                                            'manage_expenses' &&
                                                        op.invoice_show_url ? (
                                                            <AppIconAction
                                                                icon={Receipt}
                                                                label={
                                                                    op.invoice_number
                                                                        ? `View Invoice ${op.invoice_number}`
                                                                        : 'View Invoice'
                                                                }
                                                                href={
                                                                    op.invoice_show_url
                                                                }
                                                                variant="primary"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                        {op?.kind ===
                                                            'create_lorry_hire' ||
                                                        op?.kind ===
                                                            'view_lorry_hire' ? (
                                                            <AppIconAction
                                                                icon={Truck}
                                                                label={op.label}
                                                                href={op.url}
                                                                variant="primary"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                        {printUrl ? (
                                                            <AppIconAction
                                                                icon={Printer}
                                                                label={`Print Bilty ${row.lr_number}`}
                                                                href={printUrl}
                                                                variant="outline"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                        {row.cancel_url ? (
                                                            <AppIconAction
                                                                icon={Ban}
                                                                label={`Cancel Bilty ${row.lr_number}`}
                                                                onClick={() =>
                                                                    setCancelTarget(
                                                                        row,
                                                                    )
                                                                }
                                                                variant="warning"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                        {row.destroy_url ? (
                                                            <AppIconAction
                                                                icon={Trash2}
                                                                label={`Delete Bilty ${row.lr_number}`}
                                                                onClick={() =>
                                                                    setDeleteTarget(
                                                                        row,
                                                                    )
                                                                }
                                                                variant="destructive"
                                                                size="sm"
                                                            />
                                                        ) : null}
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="border-t border-[#e5e7eb] px-4 py-3">
                        <TablePagination
                            baseUrl={urls.index}
                            meta={lorryReceipts.meta}
                            query={{
                                lr_number: filters.lr_number || undefined,
                                customer_party_id:
                                    filters.customer_party_id || undefined,
                                transporter_party_id:
                                    filters.transporter_party_id || undefined,
                                vehicle_id: filters.vehicle_id || undefined,
                                status: filters.status || undefined,
                                workflow_context:
                                    filters.workflow_context || undefined,
                                ownership: filters.ownership || undefined,
                                without_lorry_hire:
                                    filters.without_lorry_hire === '1'
                                        ? '1'
                                        : undefined,
                                from_date: filters.from_date || undefined,
                                to_date: filters.to_date || undefined,
                                sort_by: activeSortBy,
                                sort_dir: activeSortDir,
                            }}
                        />
                    </div>
                </AppIndexListCard>
            </AppIndexPage>

            {cancelTarget?.cancel_url ? (
                <BiltyRemovalDialog
                    action="cancel"
                    subject={actionSubject(cancelTarget)}
                    url={cancelTarget.cancel_url}
                    onClose={() => setCancelTarget(null)}
                />
            ) : null}
            {deleteTarget?.destroy_url ? (
                <BiltyRemovalDialog
                    action="delete"
                    subject={actionSubject(deleteTarget)}
                    url={deleteTarget.destroy_url}
                    onClose={() => setDeleteTarget(null)}
                />
            ) : null}
            {statusTarget?.primary_operation?.change_status_url &&
            statusTarget.primary_operation.next_status ? (
                <BiltyStatusChangeDialog
                    subject={actionSubject(statusTarget)}
                    nextStatus={statusTarget.primary_operation.next_status}
                    url={statusTarget.primary_operation.change_status_url}
                    defaultStartingOdometer={
                        statusTarget.primary_operation.default_starting_odometer
                    }
                    tripTypeLabel={statusTarget.trip_type_label ?? 'One Way'}
                    startingOdometer={
                        statusTarget.primary_operation.starting_odometer ?? null
                    }
                    returnTo="index"
                    plan={{
                        plannedStartingOdometer:
                            statusTarget.primary_operation
                                .default_starting_odometer,
                        expectedDistance:
                            statusTarget.primary_operation.expected_distance,
                        startAt: statusTarget.lr_date
                            ? formatDisplayDate(statusTarget.lr_date)
                            : null,
                        startAtInput: statusTarget.primary_operation.start_at,
                        expectedEndAt: statusTarget.primary_operation
                            .expected_end_at
                            ? statusTarget.primary_operation.expected_end_at.replace(
                                  'T',
                                  ' ',
                              )
                            : null,
                        expectedEndAtInput:
                            statusTarget.primary_operation.expected_end_at,
                        hasPod: statusTarget.primary_operation.has_pod,
                        podCount: statusTarget.primary_operation.pod_count,
                    }}
                    onClose={() => setStatusTarget(null)}
                />
            ) : null}
        </>
    );
}
