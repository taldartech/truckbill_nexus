import { Form, Head, Link, usePage } from '@inertiajs/react';
import { Eye, Plus } from 'lucide-react';
import { useMemo } from 'react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { FormSection, PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatLifecycleDisplayDate } from '@/lib/dates';
import { TablePagination } from '@/components/table-pagination';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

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
    show_url: string;
};

type Props = {
    filters: {
        q: string;
        status: string;
        subscription_status: string;
    };
    statuses: string[];
    subscription_statuses: string[];
    urls: { index: string; create: string };
    leads: {
        data: LeadRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function displayCompanyName(lead: LeadRow): string {
    return lead.associated_company_name ?? lead.company_name ?? '—';
}

function formatSubscriptionStatus(status: string | null): string {
    if (!status) {
        return '—';
    }

    return status.replaceAll('_', ' ');
}

export default function CrmLeadsIndex({
    filters,
    statuses,
    subscription_statuses,
    urls,
    leads,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;

    const columns = useMemo<DataTableColumn<LeadRow>[]>(
        () => [
            {
                id: 'customer',
                header: 'Lead / customer',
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
                header: 'Company',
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
                header: 'CRM status',
                priority: 1,
                cell: (lead) => <WorkspaceStatusBadge status={lead.status} />,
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
        [],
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

                <FormSection title="Search & filters" columns={3}>
                    <Form action={urls.index} method="get" className="contents">
                        <div className="space-y-2 md:col-span-1">
                            <Label htmlFor="q">Search</Label>
                            <Input
                                id="q"
                                name="q"
                                className="h-9 w-52"
                                defaultValue={filters.q}
                                placeholder="Name, email, company, GSTIN"
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="status">CRM status</Label>
                            <select
                                id="status"
                                name="status"
                                defaultValue={filters.status}
                                className={selectClass}
                            >
                                <option value="all">All</option>
                                {statuses.map((status) => (
                                    <option key={status} value={status}>
                                        {status}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="subscription_status">
                                Subscription status
                            </Label>
                            <select
                                id="subscription_status"
                                name="subscription_status"
                                defaultValue={filters.subscription_status}
                                className={selectClass}
                            >
                                <option value="all">All</option>
                                <option value="none">No company yet</option>
                                {subscription_statuses.map((status) => (
                                    <option key={status} value={status}>
                                        {formatSubscriptionStatus(status)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex items-end md:col-span-3">
                            <Button type="submit" variant="info">
                                Apply filters
                            </Button>
                        </div>
                    </Form>
                </FormSection>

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
                        query={{
                            q: filters.q || undefined,
                            status:
                                filters.status === 'all'
                                    ? undefined
                                    : filters.status,
                            subscription_status:
                                filters.subscription_status === 'all'
                                    ? undefined
                                    : filters.subscription_status,
                        }}
                    />
                </div>
            </PageShell>
        </>
    );
}
