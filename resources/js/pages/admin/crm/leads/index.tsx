import { Head, Link, router, usePage } from '@inertiajs/react';
import { Eye, Plus, RotateCcw } from 'lucide-react';
import { useMemo, useState } from 'react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { PageShell } from '@/components/page-shell';
import { SearchableCombobox } from '@/components/searchable-combobox';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDate, formatLifecycleDisplayDate } from '@/lib/dates';
import { cn } from '@/lib/utils';

type LeadRow = {
    id: string;
    contact_name: string;
    email: string | null;
    mobile: string | null;
    company_name: string | null;
    associated_company_name: string | null;
    city: string | null;
    state: string | null;
    status: string;
    interested_product: string;
    interested_products?: string[];
    interested_product_labels?: string[];
    assignee: string | null;
    subscription_plan: string | null;
    subscription_status: string | null;
    renewal_date: string | null;
    display_date_label: string | null;
    display_date: string | null;
    next_follow_up_at: string | null;
    follow_up_status: string | null;
    last_action_ago: string | null;
    show_url: string;
};

type Filters = {
    q: string;
    status: string[];
    status_scope: string;
    product: string;
    assigned_to: string;
    follow_up: string;
    subscription_status: string;
    sort: string;
    direction: string;
};

type Props = {
    filters: Filters;
    can_filter_assignee: boolean;
    assignees: Array<{ id: string; label: string }>;
    products: Array<{ value: string; label: string }>;
    statuses: string[];
    subscription_statuses: string[];
    urls: { index: string; create: string };
    leads: {
        data: LeadRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
            from?: number | null;
            to?: number | null;
        };
    };
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function displayCompanyName(lead: LeadRow): string {
    return lead.associated_company_name ?? lead.company_name ?? '—';
}

function formatLabel(value: string): string {
    return value.replaceAll('_', ' ');
}

function followUpClass(status: string | null): string {
    if (status === 'overdue') {
        return 'font-medium text-destructive';
    }
    if (status === 'due_today') {
        return 'font-medium text-amber-700';
    }

    return 'text-muted-foreground';
}

function listingQuery(
    filters: Filters,
    overrides: Partial<Filters> = {},
): Record<string, string | number | undefined> {
    const next = { ...filters, ...overrides };

    return {
        q: next.q || undefined,
        status:
            next.status_scope === 'all'
                ? 'all'
                : next.status_scope === 'active'
                  ? 'active'
                  : next.status_scope === 'default'
                    ? undefined
                    : next.status.join(','),
        product: next.product || undefined,
        assigned_to: next.assigned_to || undefined,
        follow_up: next.follow_up || undefined,
        subscription_status:
            next.subscription_status === 'all'
                ? undefined
                : next.subscription_status,
        sort: next.sort === 'created_at' ? undefined : next.sort,
        direction:
            next.sort === 'created_at' && next.direction === 'desc'
                ? undefined
                : next.direction,
    };
}

export default function CrmLeadsIndex({
    filters,
    can_filter_assignee,
    assignees,
    products,
    statuses,
    subscription_statuses,
    urls,
    leads,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;

    const [search, setSearch] = useState(filters.q);
    const [status, setStatus] = useState<string[]>(filters.status);
    const [statusScope, setStatusScope] = useState(filters.status_scope);
    const [product, setProduct] = useState(filters.product);
    const [assignedTo, setAssignedTo] = useState(filters.assigned_to);
    const [followUp, setFollowUp] = useState(filters.follow_up);
    const [subscriptionStatus, setSubscriptionStatus] = useState(
        filters.subscription_status,
    );

    const visit = (nextFilters: Filters) => {
        router.get(urls.index, listingQuery(nextFilters), {
            preserveState: true,
            replace: true,
        });
    };

    const applyFilters = (overrides: Partial<Filters> = {}) => {
        visit({
            ...filters,
            q: search,
            status,
            status_scope: statusScope,
            product,
            assigned_to: assignedTo,
            follow_up: followUp,
            subscription_status: subscriptionStatus,
            ...overrides,
        });
    };

    const resetFilters = () => {
        router.get(urls.index, {}, { replace: true });
    };

    const toggleStatus = (value: string) => {
        const nextStatus = status.includes(value)
            ? status.filter((item) => item !== value)
            : [...status, value];
        const nextScope = nextStatus.length === 0 ? 'all' : 'custom';
        setStatus(nextStatus);
        setStatusScope(nextScope);
        applyFilters({ status: nextStatus, status_scope: nextScope });
    };

    const clearStatuses = () => {
        setStatus([]);
        setStatusScope('all');
        applyFilters({ status: [], status_scope: 'all' });
    };

    const toggleSort = (column: string) => {
        const direction =
            filters.sort === column && filters.direction === 'asc'
                ? 'desc'
                : 'asc';
        applyFilters({ sort: column, direction });
    };

    const sortHeader = (label: string, column: string) => (
        <button
            type="button"
            className="inline-flex items-center gap-1 font-medium hover:underline"
            onClick={() => toggleSort(column)}
        >
            {label}
            {filters.sort === column
                ? filters.direction === 'asc'
                    ? ' ↑'
                    : ' ↓'
                : ''}
        </button>
    );

    const columns = useMemo<DataTableColumn<LeadRow>[]>(
        () => [
            {
                id: 'customer',
                header: sortHeader('Lead / customer', 'name'),
                priority: 0,
                cell: (lead) => (
                    <div>
                        <div className="font-medium">{lead.contact_name}</div>
                        <div className="text-xs text-muted-foreground">
                            {lead.email ?? '—'}
                        </div>
                    </div>
                ),
            },
            {
                id: 'company',
                header: sortHeader('Company', 'company_name'),
                priority: 0,
                cell: (lead) => displayCompanyName(lead),
            },
            {
                id: 'contact',
                header: 'Contact / mobile',
                priority: 2,
                cell: (lead) => lead.mobile ?? '—',
            },
            {
                id: 'city',
                header: 'City',
                priority: 3,
                cell: (lead) => lead.city ?? '—',
            },
            {
                id: 'product',
                header: 'Interested products',
                priority: 3,
                cell: (lead) =>
                    (lead.interested_product_labels ?? []).length > 0
                        ? lead.interested_product_labels!.join(', ')
                        : lead.interested_product === 'undecided'
                          ? '—'
                          : lead.interested_product,
            },
            {
                id: 'assignee',
                header: 'Assignee',
                priority: 2,
                cell: (lead) => lead.assignee ?? 'Unassigned',
            },
            {
                id: 'crm_status',
                header: sortHeader('CRM status', 'status'),
                priority: 1,
                cell: (lead) => <WorkspaceStatusBadge status={lead.status} />,
            },
            {
                id: 'next_follow_up',
                header: sortHeader('Next follow-up', 'next_follow_up_at'),
                priority: 2,
                cell: (lead) => (
                    <div className={followUpClass(lead.follow_up_status)}>
                        <div>{formatDisplayDate(lead.next_follow_up_at)}</div>
                        {lead.follow_up_status ? (
                            <div className="text-xs capitalize">
                                {formatLabel(lead.follow_up_status)}
                            </div>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'subscription_plan',
                header: 'Subscription plan',
                priority: 3,
                cell: (lead) => lead.subscription_plan ?? '—',
            },
            {
                id: 'subscription_status',
                header: 'Subscription status',
                priority: 2,
                className: 'capitalize',
                cell: (lead) => (
                    <WorkspaceStatusBadge
                        status={lead.subscription_status ?? 'none'}
                    />
                ),
            },
            {
                id: 'renewal',
                header: 'Lifecycle date',
                priority: 3,
                className: 'text-xs text-muted-foreground',
                cell: (lead) =>
                    formatLifecycleDisplayDate(
                        lead.display_date_label,
                        lead.display_date ?? lead.renewal_date,
                    ),
            },
        ],
        [filters.direction, filters.sort],
    );

    return (
        <>
            <Head title="CRM Leads" />
            <PageShell
                title="Leads"
                actions={
                    <Button asChild variant="default">
                        <Link href={urls.create}>
                            <Plus className="size-4" aria-hidden />
                            Create lead
                        </Link>
                    </Button>
                }
            >
                <PortalFlashBanner message={flash?.success} />

                <form
                    className="flex max-w-full min-w-0 flex-col gap-3 rounded-xl border border-border bg-card p-3 shadow-xs"
                    onSubmit={(event) => {
                        event.preventDefault();
                        applyFilters();
                    }}
                >
                    <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-end">
                        <div className="col-span-2 min-w-0 sm:w-64">
                            <Label htmlFor="q" className="mb-1 block">
                                Search
                            </Label>
                            <Input
                                id="q"
                                name="q"
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder="Name, email, mobile, company"
                                className="h-9"
                            />
                        </div>
                        <div className="min-w-0 sm:w-40">
                            <Label htmlFor="product" className="mb-1 block">
                                Product
                            </Label>
                            <select
                                id="product"
                                name="product"
                                value={product}
                                onChange={(event) =>
                                    setProduct(event.target.value)
                                }
                                className={selectClass}
                            >
                                <option value="">All</option>
                                {products.map((item) => (
                                    <option key={item.value} value={item.value}>
                                        {item.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="min-w-0 sm:w-40">
                            <Label htmlFor="follow_up" className="mb-1 block">
                                Follow-up
                            </Label>
                            <select
                                id="follow_up"
                                name="follow_up"
                                value={followUp}
                                onChange={(event) =>
                                    setFollowUp(event.target.value)
                                }
                                className={selectClass}
                            >
                                <option value="">All</option>
                                <option value="overdue">Overdue</option>
                                <option value="due_today">Due today</option>
                                <option value="upcoming">Upcoming</option>
                            </select>
                        </div>
                        {can_filter_assignee ? (
                            <div className="col-span-2 min-w-0 sm:w-52">
                                <SearchableCombobox
                                    id="assigned_to"
                                    name="assigned_to"
                                    label="Assign to"
                                    options={[
                                        {
                                            id: 'unassigned',
                                            label: 'Unassigned',
                                        },
                                        ...assignees,
                                    ]}
                                    value={assignedTo}
                                    onValueChange={(id) => setAssignedTo(id)}
                                    placeholder="All executives"
                                    emptyMessage="No executives found."
                                    clearable
                                />
                            </div>
                        ) : null}
                        <div className="min-w-0 sm:w-44">
                            <Label
                                htmlFor="subscription_status"
                                className="mb-1 block"
                            >
                                Subscription
                            </Label>
                            <select
                                id="subscription_status"
                                name="subscription_status"
                                value={subscriptionStatus}
                                onChange={(event) =>
                                    setSubscriptionStatus(event.target.value)
                                }
                                className={selectClass}
                            >
                                <option value="all">All</option>
                                <option value="none">No company yet</option>
                                {subscription_statuses.map((item) => (
                                    <option key={item} value={item}>
                                        {formatLabel(item)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="col-span-2 flex items-center gap-2">
                            <Button type="submit" size="sm" className="h-9">
                                Apply Filters
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-9"
                                onClick={resetFilters}
                            >
                                <RotateCcw className="size-3.5" aria-hidden />
                                Reset Filters
                            </Button>
                        </div>
                    </div>

                    <div>
                        <Label className="mb-1 block">Status</Label>
                        <div className="flex flex-wrap gap-1.5">
                            <button
                                type="button"
                                className={cn(
                                    'rounded-md border px-2.5 py-1 text-sm capitalize',
                                    status.length === 0
                                        ? 'border-primary bg-primary/10 text-primary'
                                        : 'border-border bg-background text-muted-foreground hover:border-primary/40 hover:text-foreground',
                                )}
                                onClick={clearStatuses}
                            >
                                All
                            </button>
                            {statuses.map((item) => (
                                <button
                                    key={item}
                                    type="button"
                                    className={cn(
                                        'rounded-md border px-2.5 py-1 text-sm capitalize',
                                        status.includes(item)
                                            ? 'border-primary bg-primary/10 text-primary'
                                            : 'border-border bg-background text-muted-foreground hover:border-primary/40 hover:text-foreground',
                                    )}
                                    onClick={() => toggleStatus(item)}
                                >
                                    {formatLabel(item)}
                                </button>
                            ))}
                        </div>
                    </div>
                </form>

                <div className="overflow-hidden rounded-xl border border-border bg-card shadow-xs">
                    <ResponsiveDataTable
                        caption="CRM leads with company and subscription context"
                        columns={columns}
                        rows={leads.data}
                        rowKey={(lead) => lead.id}
                        emptyTitle="No leads found"
                        emptyDescription="Create a lead or adjust filters."
                        actions={(lead) => (
                            <AppIconAction
                                icon={Eye}
                                label="View lead workspace"
                                href={lead.show_url}
                                variant="info"
                            />
                        )}
                    />
                    <TablePagination
                        baseUrl={urls.index}
                        meta={leads.meta}
                        query={listingQuery(filters)}
                    />
                </div>
            </PageShell>
        </>
    );
}
