import { Head, Link, router, usePage } from '@inertiajs/react';
import { Download, Eye, Plus, Printer } from 'lucide-react';
import { useMemo, useState } from 'react';
import {
    PortalErrorList,
    PortalFlashBanner,
} from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';
import { formatDisplayDateSmart } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type PreInvoiceRow = {
    id: string;
    pre_invoice_number: string;
    pre_invoice_date: string;
    customer_name: string;
    company_name: string | null;
    plan_summary: string | null;
    billing_period: string | null;
    total_amount: string;
    received_amount: string;
    outstanding_amount: string;
    status: string;
    can_edit: boolean;
    show_url: string;
    edit_url: string;
    print_url: string;
    download_url: string;
};

type Paginated<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
};

type Props = {
    filters: { status: string; q: string };
    pre_invoices: Paginated<PreInvoiceRow>;
    can_manage: boolean;
    can_record: boolean;
    urls: { create: string; index: string };
};

const selectClass =
    'flex h-8 w-full rounded-md border border-input bg-transparent px-2.5 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function AdminPreInvoicesIndex({
    filters,
    pre_invoices,
    can_manage,
    can_record,
    urls,
}: Props) {
    const { flash, errors } = usePage<{
        flash?: { success?: string | null };
        errors?: Record<string, string>;
    }>().props;

    const [search, setSearch] = useState(filters.q);
    const [status, setStatus] = useState(filters.status);

    const applyFilters = (e: React.FormEvent) => {
        e.preventDefault();
        router.get(
            urls.index,
            {
                q: search || undefined,
                status: status !== 'all' ? status : undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const columns = useMemo<DataTableColumn<PreInvoiceRow>[]>(
        () => [
            {
                id: 'number',
                header: 'Pre-Invoice Number',
                priority: 0,
                cell: (row) => (
                    <Link
                        href={row.show_url}
                        className="font-medium underline-offset-2 hover:underline"
                    >
                        {row.pre_invoice_number}
                    </Link>
                ),
            },
            {
                id: 'date',
                header: 'Date',
                priority: 0,
                cell: (row) => formatDisplayDateSmart(row.pre_invoice_date),
            },
            {
                id: 'customer',
                header: 'Customer / Company',
                priority: 0,
                cell: (row) => (
                    <div>
                        <div className="font-medium">{row.customer_name}</div>
                        {row.company_name &&
                        row.company_name !== row.customer_name ? (
                            <div className="text-xs text-muted-foreground">
                                {row.company_name}
                            </div>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'plans',
                header: 'Subscription Plans',
                priority: 1,
                className: 'text-xs',
                cell: (row) => row.plan_summary || '—',
            },
            {
                id: 'period',
                header: 'Billing Period',
                priority: 1,
                className: 'capitalize text-xs',
                cell: (row) => (row.billing_period ?? '—').replaceAll('_', ' '),
            },
            {
                id: 'total',
                header: 'Total Amount',
                priority: 0,
                cell: (row) => formatAmount(row.total_amount),
            },
            {
                id: 'received',
                header: 'Received Amount',
                priority: 1,
                cell: (row) => formatAmount(row.received_amount),
            },
            {
                id: 'outstanding',
                header: 'Outstanding Amount',
                priority: 0,
                cell: (row) => formatAmount(row.outstanding_amount),
            },
            {
                id: 'status',
                header: 'Status',
                priority: 0,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.status.replaceAll('_', ' ')}
                    />
                ),
            },
            {
                id: 'actions',
                header: 'Actions',
                priority: 0,
                cell: (row) => (
                    <div className="flex flex-wrap items-center gap-1">
                        <AppIconAction
                            icon={Eye}
                            label="View"
                            href={row.show_url}
                        />
                        <AppIconAction
                            icon={Printer}
                            label="Print"
                            href={row.print_url}
                            external
                        />
                        <AppIconAction
                            icon={Download}
                            label="Download PDF"
                            href={row.download_url}
                            external
                        />
                        {can_manage && row.can_edit ? (
                            <Link
                                href={row.edit_url}
                                className="text-xs underline-offset-2 hover:underline"
                            >
                                Edit
                            </Link>
                        ) : null}
                        {can_manage &&
                        !['draft', 'cancelled'].includes(row.status) ? (
                            <Link
                                href={row.show_url}
                                className="text-xs underline-offset-2 hover:underline"
                            >
                                Send Email
                            </Link>
                        ) : null}
                        {can_record &&
                        ['awaiting_payment', 'partially_paid'].includes(
                            row.status,
                        ) ? (
                            <Link
                                href={`${row.show_url}#record-payment`}
                                className="text-xs underline-offset-2 hover:underline"
                            >
                                Record Payment
                            </Link>
                        ) : null}
                        {can_manage &&
                        !['paid', 'cancelled'].includes(row.status) ? (
                            <Link
                                href={`${row.show_url}#cancel`}
                                className="text-xs underline-offset-2 hover:underline"
                            >
                                Cancel
                            </Link>
                        ) : null}
                    </div>
                ),
            },
        ],
        [can_manage, can_record],
    );

    return (
        <>
            <Head title="Pre-Invoices" />
            <PageShell
                title="Pre-Invoices"
                actions={
                    can_manage ? (
                        <Button asChild size="sm">
                            <Link
                                href={urls.create}
                                className="inline-flex items-center gap-1.5"
                            >
                                <Plus className="size-3.5" aria-hidden />
                                Create Pre-Invoice
                            </Link>
                        </Button>
                    ) : null
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <PortalErrorList errors={errors} />

                <form
                    onSubmit={applyFilters}
                    className="grid gap-3 rounded-lg border p-3 sm:grid-cols-3"
                >
                    <div className="space-y-1">
                        <Label htmlFor="q">Search</Label>
                        <Input
                            id="q"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Number, customer, plan…"
                            className="h-9"
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="status">Status</Label>
                        <select
                            id="status"
                            className={selectClass}
                            value={status}
                            onChange={(e) => setStatus(e.target.value)}
                        >
                            <option value="all">All</option>
                            <option value="draft">Draft</option>
                            <option value="awaiting_payment">
                                Awaiting Payment
                            </option>
                            <option value="partially_paid">
                                Partially Paid
                            </option>
                            <option value="paid">Paid</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </div>
                    <div className="flex items-end">
                        <Button type="submit" size="sm">
                            Apply filters
                        </Button>
                    </div>
                </form>

                <ResponsiveDataTable
                    caption="Pre-invoice register"
                    columns={columns}
                    rows={pre_invoices.data}
                    rowKey={(row) => row.id}
                    emptyTitle="No pre-invoices found"
                    emptyDescription="Create a pre-invoice to collect subscription payment later."
                    actions={(row) => (
                        <AppIconAction
                            icon={Eye}
                            label="View pre-invoice"
                            href={row.show_url}
                            variant="info"
                        />
                    )}
                />

                {pre_invoices.last_page > 1 ? (
                    <div className="flex flex-wrap gap-2">
                        {pre_invoices.links.map((link, index) =>
                            link.url ? (
                                <Button
                                    key={`${link.label}-${index}`}
                                    asChild
                                    size="sm"
                                    variant={
                                        link.active ? 'default' : 'outline'
                                    }
                                    className="h-8 px-2.5 text-xs"
                                >
                                    <Link
                                        href={link.url}
                                        dangerouslySetInnerHTML={{
                                            __html: link.label,
                                        }}
                                    />
                                </Button>
                            ) : null,
                        )}
                    </div>
                ) : null}
            </PageShell>
        </>
    );
}
