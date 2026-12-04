import { Head, Link, router, usePage } from '@inertiajs/react';
import { Filter, Plus, RotateCcw, Search } from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDate } from '@/lib/dates';

type EnquiryRegisterRow = {
    id: string;
    enquiry_number: string;
    received_at: string | null;
    enquiry_date: string | null;
    customer_label: string;
    from_label: string;
    to_label: string;
    vehicle_type_name: string | null;
    vehicle_quantity: number;
    weight_mt: string | null;
    quotations_count: number;
    finalized_transporter_name: string | null;
    status: string;
    status_label: string;
    source: string;
    primary_action: {
        key: string;
        label: string;
        href: string;
    };
    show_url: string;
    linked_bilty_url: string | null;
    linked_lorry_hire_url: string | null;
};

type RegisterFilters = {
    q: string;
    date_from: string;
    date_to: string;
    status: string;
    customer_party_id: string;
    from_station: string;
    to_station: string;
    source: string;
    assigned_user_id: string;
    unassigned: boolean;
};

type Props = {
    company: { id: string; name: string };
    branch: { id: string; name: string };
    filters: RegisterFilters;
    status_options: { value: string; label: string }[];
    source_options: { value: string; label: string }[];
    customers: PartyOption[];
    assignable_users: { id: number; name: string; email: string | null }[];
    can_create: boolean;
    can_include_unassigned: boolean;
    enquiries: {
        data: EnquiryRegisterRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
            includes_unassigned: boolean;
        };
    };
    urls: {
        index: string;
        create: string;
        parties_options?: string;
        masters: string;
    };
};

export default function BranchEnquiriesIndex({
    branch,
    filters,
    status_options,
    source_options,
    customers,
    assignable_users,
    can_create,
    can_include_unassigned,
    enquiries,
    urls,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;

    const [search, setSearch] = useState(filters.q ?? '');
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? '');
    const [dateTo, setDateTo] = useState(filters.date_to ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [customerPartyId, setCustomerPartyId] = useState(
        filters.customer_party_id ?? '',
    );
    const [fromStation, setFromStation] = useState(filters.from_station ?? '');
    const [toStation, setToStation] = useState(filters.to_station ?? '');
    const [source, setSource] = useState(filters.source ?? '');
    const [assignedUserId, setAssignedUserId] = useState(
        filters.assigned_user_id ?? '',
    );
    const [unassigned, setUnassigned] = useState(Boolean(filters.unassigned));

    const applyFilters = (e?: React.FormEvent) => {
        e?.preventDefault();
        router.get(
            urls.index,
            {
                q: search.trim() || undefined,
                date_from: dateFrom || undefined,
                date_to: dateTo || undefined,
                status: status || undefined,
                customer_party_id: customerPartyId || undefined,
                from_station: fromStation.trim() || undefined,
                to_station: toStation.trim() || undefined,
                source: source || undefined,
                assigned_user_id: assignedUserId || undefined,
                unassigned: unassigned ? '1' : undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const resetFilters = () => {
        setSearch('');
        setDateFrom('');
        setDateTo('');
        setStatus('');
        setCustomerPartyId('');
        setFromStation('');
        setToStation('');
        setSource('');
        setAssignedUserId('');
        setUnassigned(false);
        router.get(urls.index, {}, { preserveState: true, replace: true });
    };

    const columns = useMemo<DataTableColumn<EnquiryRegisterRow>[]>(
        () => [
            {
                id: 'enquiry_number',
                header: 'Enq #',
                priority: 0,
                className: 'font-mono text-xs font-semibold whitespace-nowrap',
                cell: (row) => (
                    <Link
                        href={row.show_url}
                        className="text-primary underline-offset-4 hover:underline"
                    >
                        {row.enquiry_number}
                    </Link>
                ),
            },
            {
                id: 'received_date',
                header: 'Date',
                priority: 1,
                className: 'tabular-nums text-[11px] whitespace-nowrap',
                cell: (row) =>
                    formatDisplayDate(row.enquiry_date ?? row.received_at),
            },
            {
                id: 'customer',
                header: 'Customer',
                priority: 1,
                className: 'text-xs',
                cell: (row) => (
                    <span
                        className="block max-w-[84px] truncate font-medium"
                        title={row.customer_label}
                    >
                        {row.customer_label}
                    </span>
                ),
            },
            {
                id: 'from',
                header: 'From',
                priority: 2,
                className: 'text-xs',
                cell: (row) => (
                    <span
                        className="block max-w-[64px] truncate"
                        title={row.from_label}
                    >
                        {row.from_label}
                    </span>
                ),
            },
            {
                id: 'to',
                header: 'To',
                priority: 2,
                className: 'text-xs',
                cell: (row) => (
                    <span
                        className="block max-w-[64px] truncate"
                        title={row.to_label}
                    >
                        {row.to_label}
                    </span>
                ),
            },
            {
                id: 'vehicle_type',
                header: 'Vehicle',
                priority: 2,
                className: 'text-xs',
                cell: (row) => {
                    const label = row.vehicle_type_name
                        ? row.vehicle_quantity > 1
                            ? `${row.vehicle_type_name} × ${row.vehicle_quantity}`
                            : row.vehicle_type_name
                        : `${row.vehicle_quantity} Vehicle(s)`;
                    return (
                        <span
                            className="block max-w-[62px] truncate"
                            title={label}
                        >
                            {label}
                        </span>
                    );
                },
            },
            {
                id: 'weight',
                header: 'Weight',
                priority: 3,
                className: 'tabular-nums text-[11px] whitespace-nowrap',
                cell: (row) =>
                    row.weight_mt ? `${parseFloat(row.weight_mt)} MT` : '—',
            },
            {
                id: 'quotations_received',
                header: 'Quotes',
                priority: 3,
                className: 'text-center tabular-nums text-xs',
                cell: (row) => String(row.quotations_count ?? 0),
            },
            {
                id: 'finalized_transporter',
                header: 'Transporter',
                priority: 2,
                className: 'text-xs',
                cell: (row) => {
                    const name = row.finalized_transporter_name || '—';
                    return (
                        <span
                            className="block max-w-[68px] truncate"
                            title={name}
                        >
                            {name}
                        </span>
                    );
                },
            },
            {
                id: 'status',
                header: 'Status',
                priority: 1,
                className: 'whitespace-nowrap',
                cell: (row) => (
                    <WorkspaceStatusBadge status={row.status_label} />
                ),
            },
        ],
        [],
    );

    const activeQuery = {
        q: search.trim() || undefined,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        status: status || undefined,
        customer_party_id: customerPartyId || undefined,
        from_station: fromStation.trim() || undefined,
        to_station: toStation.trim() || undefined,
        source: source || undefined,
        assigned_user_id: assignedUserId || undefined,
        unassigned: unassigned ? '1' : undefined,
    };

    return (
        <>
            <Head title={`Enquiries · ${branch.name}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title="Enquiries"
                    toolbar={
                        can_create ? (
                            <Link
                                href={urls.create}
                                className="app-index-header-btn"
                            >
                                <Plus className="h-3.5 w-3.5" />
                                Create enquiry
                            </Link>
                        ) : null
                    }
                >
                    {flash?.success ? (
                        <p
                            role="status"
                            className="border-b border-[#e5e7eb] bg-[#f8fafc] px-4 py-2 text-sm text-[#334155]"
                        >
                            {flash.success}
                        </p>
                    ) : null}

                    <AppIndexFilters onSubmit={applyFilters}>
                        <div className="grid w-full gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <div className="space-y-1">
                                <Label htmlFor="filter-q" className="text-xs">
                                    Search
                                </Label>
                                <div className="relative">
                                    <Search className="pointer-events-none absolute top-2.5 left-2.5 size-3.5 text-muted-foreground" />
                                    <Input
                                        id="filter-q"
                                        value={search}
                                        onChange={(e) =>
                                            setSearch(e.target.value)
                                        }
                                        placeholder="Enquiry No., Customer, Reference..."
                                        className="h-9 pl-8 text-sm"
                                    />
                                </div>
                            </div>

                            <div className="space-y-1">
                                <Label
                                    htmlFor="filter-status"
                                    className="text-xs"
                                >
                                    Status
                                </Label>
                                <select
                                    id="filter-status"
                                    value={status}
                                    onChange={(e) => setStatus(e.target.value)}
                                    className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    <option value="">All Statuses</option>
                                    {status_options.map((opt) => (
                                        <option
                                            key={opt.value}
                                            value={opt.value}
                                        >
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div>
                                <SearchablePartySelect
                                    id="filter-customer"
                                    name="customer_party_id"
                                    label="Customer"
                                    role="customer"
                                    options={customers}
                                    searchUrl={urls.parties_options}
                                    value={customerPartyId}
                                    onValueChange={setCustomerPartyId}
                                />
                            </div>

                            <div className="space-y-1">
                                <Label
                                    htmlFor="filter-source"
                                    className="text-xs"
                                >
                                    Enquiry Source
                                </Label>
                                <select
                                    id="filter-source"
                                    value={source}
                                    onChange={(e) => setSource(e.target.value)}
                                    className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    <option value="">All Sources</option>
                                    {source_options.map((opt) => (
                                        <option
                                            key={opt.value}
                                            value={opt.value}
                                        >
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="space-y-1">
                                <Label
                                    htmlFor="filter-from"
                                    className="text-xs"
                                >
                                    From Station
                                </Label>
                                <Input
                                    id="filter-from"
                                    value={fromStation}
                                    onChange={(e) =>
                                        setFromStation(e.target.value)
                                    }
                                    placeholder="Origin city / station"
                                    className="h-9 text-sm"
                                />
                            </div>

                            <div className="space-y-1">
                                <Label htmlFor="filter-to" className="text-xs">
                                    To Station
                                </Label>
                                <Input
                                    id="filter-to"
                                    value={toStation}
                                    onChange={(e) =>
                                        setToStation(e.target.value)
                                    }
                                    placeholder="Destination city / station"
                                    className="h-9 text-sm"
                                />
                            </div>

                            <div className="grid grid-cols-2 gap-2">
                                <div className="space-y-1">
                                    <Label
                                        htmlFor="filter-date-from"
                                        className="text-xs"
                                    >
                                        From Date
                                    </Label>
                                    <Input
                                        id="filter-date-from"
                                        type="date"
                                        value={dateFrom}
                                        onChange={(e) =>
                                            setDateFrom(e.target.value)
                                        }
                                        className="h-9 text-xs"
                                    />
                                </div>
                                <div className="space-y-1">
                                    <Label
                                        htmlFor="filter-date-to"
                                        className="text-xs"
                                    >
                                        To Date
                                    </Label>
                                    <Input
                                        id="filter-date-to"
                                        type="date"
                                        value={dateTo}
                                        onChange={(e) =>
                                            setDateTo(e.target.value)
                                        }
                                        className="h-9 text-xs"
                                    />
                                </div>
                            </div>

                            <div className="space-y-1">
                                <Label
                                    htmlFor="filter-assigned-user"
                                    className="text-xs"
                                >
                                    Assigned User
                                </Label>
                                <select
                                    id="filter-assigned-user"
                                    value={assignedUserId}
                                    onChange={(e) =>
                                        setAssignedUserId(e.target.value)
                                    }
                                    className="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                >
                                    <option value="">All Users</option>
                                    {assignable_users.map((u) => (
                                        <option key={u.id} value={String(u.id)}>
                                            {u.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <div className="flex w-full flex-wrap items-center justify-between gap-2 pt-1">
                            {can_include_unassigned ? (
                                <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                    <input
                                        type="checkbox"
                                        name="unassigned"
                                        checked={unassigned}
                                        onChange={(e) =>
                                            setUnassigned(e.target.checked)
                                        }
                                    />
                                    Include company unassigned queue
                                </label>
                            ) : (
                                <span />
                            )}

                            <div className="flex items-center gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={resetFilters}
                                >
                                    <RotateCcw className="mr-1.5 size-3.5" />
                                    Reset
                                </Button>
                                <Button
                                    type="submit"
                                    size="sm"
                                    className="bg-[#2FB36F] text-white hover:bg-[#279960]"
                                >
                                    <Filter className="mr-1.5 size-3.5" />
                                    Apply Filters
                                </Button>
                            </div>
                        </div>
                    </AppIndexFilters>

                    <div className="p-4">
                        <ResponsiveDataTable
                            caption="Enquiries Register"
                            className="lg:[&_table]:min-w-0 [&_td]:px-1.5 [&_td:last-child]:min-w-0 [&_th]:px-1.5 [&_th]:text-[11px] [&_th:last-child]:min-w-0"
                            columns={columns}
                            rows={enquiries.data}
                            rowKey={(row) => row.id}
                            emptyTitle="No enquiries found"
                            emptyDescription="Create an enquiry or adjust the filters above."
                            actions={(row) => (
                                <Button
                                    asChild
                                    size="sm"
                                    variant="outline"
                                    className="h-7 px-2 text-[11px] whitespace-nowrap"
                                >
                                    <Link href={row.primary_action.href}>
                                        {row.primary_action.label}
                                    </Link>
                                </Button>
                            )}
                        />

                        <TablePagination
                            baseUrl={urls.index}
                            meta={enquiries.meta}
                            query={activeQuery}
                        />
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
