import { Head, Link, router, usePage } from '@inertiajs/react';
import { Eye, Plus } from 'lucide-react';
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

type ReceiptRow = {
    id: string;
    payment_date: string | null;
    company: string | null;
    company_id: string;
    purpose: string | null;
    source: string;
    payment_mode: string;
    amount_received: string;
    allocated_amount: string;
    unallocated_amount: string;
    verification_status: string;
    activation_status: string;
    transaction_reference: string | null;
    recorded_by: string | null;
    verified_by: string | null;
    show_url: string;
};

type Paginated<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
};

type Props = {
    filters: {
        status: string;
        source: string;
        q: string;
        company_id: string;
    };
    receipts: Paginated<ReceiptRow>;
    can_record: boolean;
    can_verify: boolean;
    urls: { create: string; index: string };
};

const selectClass =
    'flex h-8 w-full rounded-md border border-input bg-transparent px-2.5 text-xs shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

export default function AdminDirectPaymentsIndex({
    filters,
    receipts,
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

    const columns = useMemo<DataTableColumn<ReceiptRow>[]>(
        () => [
            {
                id: 'date',
                header: 'Payment Date',
                priority: 0,
                cell: (row) => formatDisplayDateSmart(row.payment_date),
            },
            {
                id: 'company',
                header: 'Company',
                priority: 0,
                cell: (row) => (
                    <div className="font-medium">{row.company || '—'}</div>
                ),
            },
            {
                id: 'purpose',
                header: 'Purpose',
                priority: 1,
                className: 'capitalize text-xs',
                cell: (row) =>
                    (row.purpose ?? 'subscription').replaceAll('_', ' '),
            },
            {
                id: 'source',
                header: 'Source',
                priority: 2,
                cell: () => 'Direct payment',
            },
            {
                id: 'mode',
                header: 'Mode',
                priority: 1,
                className: 'uppercase text-xs',
                cell: (row) => row.payment_mode.replaceAll('_', ' '),
            },
            {
                id: 'amount',
                header: 'Received',
                priority: 0,
                cell: (row) => formatAmount(row.amount_received),
            },
            {
                id: 'allocated',
                header: 'Allocated',
                priority: 2,
                cell: (row) => formatAmount(row.allocated_amount),
            },
            {
                id: 'unallocated',
                header: 'Unallocated',
                priority: 2,
                cell: (row) => formatAmount(row.unallocated_amount),
            },
            {
                id: 'verification',
                header: 'Verification',
                priority: 1,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.verification_status.replaceAll('_', ' ')}
                    />
                ),
            },
            {
                id: 'activation',
                header: 'Activation',
                priority: 2,
                cell: (row) => (
                    <WorkspaceStatusBadge
                        status={row.activation_status.replaceAll('_', ' ')}
                    />
                ),
            },
            {
                id: 'recorded',
                header: 'Recorded By',
                priority: 3,
                className: 'text-xs text-muted-foreground',
                cell: (row) => row.recorded_by || '—',
            },
        ],
        [],
    );

    return (
        <>
            <Head title="Direct payments" />
            <PageShell
                title="Direct payments"
                description="Offline bank-transfer receipts for subscription purchases and renewals."
                actions={
                    can_record ? (
                        <Button asChild size="sm">
                            <Link
                                href={urls.create}
                                className="inline-flex items-center gap-1.5"
                            >
                                <Plus className="size-3.5" aria-hidden />
                                Record Payment & Activate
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
                            placeholder="Company, UTR, payer…"
                            className="h-8"
                        />
                    </div>
                    <div className="space-y-1">
                        <Label htmlFor="status">Verification status</Label>
                        <select
                            id="status"
                            className={selectClass}
                            value={status}
                            onChange={(e) => setStatus(e.target.value)}
                        >
                            <option value="all">All</option>
                            <option value="pending_verification">
                                Pending verification
                            </option>
                            <option value="verified">Verified</option>
                            <option value="applied">Applied</option>
                            <option value="rejected">Rejected</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </div>
                    <div className="flex items-end">
                        <Button type="submit" size="sm" className="h-8">
                            Apply filters
                        </Button>
                    </div>
                </form>

                <ResponsiveDataTable
                    caption="Direct payment register"
                    columns={columns}
                    rows={receipts.data}
                    rowKey={(row) => row.id}
                    emptyTitle="No direct payments recorded"
                    emptyDescription="Recorded bank transfers and cheque receipts will appear here."
                    actions={(row) => (
                        <AppIconAction
                            icon={Eye}
                            label="View payment"
                            href={row.show_url}
                            variant="info"
                        />
                    )}
                />

                {receipts.last_page > 1 ? (
                    <div className="flex flex-wrap gap-2">
                        {receipts.links.map((link, index) =>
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
                            ) : (
                                <span
                                    key={`${link.label}-${index}`}
                                    className="px-2 text-xs text-muted-foreground"
                                    dangerouslySetInnerHTML={{
                                        __html: link.label,
                                    }}
                                />
                            ),
                        )}
                    </div>
                ) : null}
            </PageShell>
        </>
    );
}
