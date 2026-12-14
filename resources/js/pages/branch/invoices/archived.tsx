import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Eye, Filter, RotateCcw } from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import { TablePagination } from '@/components/table-pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type ArchivedInvoiceRow = {
    id: string;
    source: string;
    source_label: string;
    invoice_number: string;
    manual_invoice_number?: string | null;
    invoice_date: string | null;
    billing_customer_name: string | null;
    lr_numbers: string[];
    invoice_status: string;
    payment_status: string;
    invoice_total: string;
    deleted_at?: string | null;
    deleted_by_name?: string | null;
    deletion_reason?: string | null;
    urls: { show: string };
};

type Props = {
    filters: {
        q: string;
        customer_id: string | null;
        source: string | null;
        payment_status: string | null;
        invoice_status: string | null;
    };
    permissions: {
        can_view_freight: boolean;
    };
    sourceOptions: Array<{ value: string; label: string }>;
    customerOptions: Array<{ id: string; name: string }>;
    invoices: {
        data: ArchivedInvoiceRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    urls: {
        index: string;
        active_index: string;
        parties_options?: string;
    };
};

export default function ArchivedInvoicesIndex({
    filters,
    permissions,
    sourceOptions,
    customerOptions,
    invoices,
    urls,
}: Props) {
    const [q, setQ] = useState(filters.q);
    const [customerId, setCustomerId] = useState(filters.customer_id ?? '');
    const [source, setSource] = useState(filters.source ?? '');
    const [paymentStatus, setPaymentStatus] = useState(
        filters.payment_status ?? '',
    );
    const [invoiceStatus, setInvoiceStatus] = useState(
        filters.invoice_status ?? '',
    );

    const columns = useMemo<DataTableColumn<ArchivedInvoiceRow>[]>(
        () => [
            {
                id: 'number',
                header: 'Invoice',
                priority: 0,
                className: 'whitespace-nowrap font-medium',
                cell: (row) =>
                    row.manual_invoice_number
                        ? `${row.invoice_number} (${row.manual_invoice_number})`
                        : row.invoice_number,
            },
            {
                id: 'date',
                header: 'Date',
                priority: 0,
                className: 'whitespace-nowrap',
                cell: (row) => row.invoice_date ?? '—',
            },
            {
                id: 'customer',
                header: 'Customer',
                priority: 1,
                className: 'max-w-[12rem] truncate',
                cell: (row) => row.billing_customer_name ?? '—',
            },
            {
                id: 'source',
                header: 'Source',
                priority: 1,
                className: 'whitespace-nowrap',
                cell: (row) => row.source_label,
            },
            {
                id: 'lrs',
                header: 'LR refs',
                priority: 2,
                className: 'max-w-[12rem] truncate',
                cell: (row) => row.lr_numbers.join(', ') || '—',
            },
            {
                id: 'total',
                header: 'Total',
                priority: 2,
                className: 'whitespace-nowrap tabular-nums',
                cell: (row) =>
                    permissions.can_view_freight
                        ? formatAmount(row.invoice_total)
                        : '—',
            },
            {
                id: 'deleted',
                header: 'Deleted',
                priority: 1,
                className: 'whitespace-nowrap text-xs',
                cell: (row) => (
                    <div>
                        <div>{row.deleted_at ?? '—'}</div>
                        {row.deleted_by_name ? (
                            <div className="text-muted-foreground">
                                by {row.deleted_by_name}
                            </div>
                        ) : null}
                    </div>
                ),
            },
            {
                id: 'reason',
                header: 'Reason',
                priority: 2,
                className: 'max-w-[14rem] truncate text-xs',
                cell: (row) => row.deletion_reason ?? '—',
            },
        ],
        [permissions.can_view_freight],
    );

    const applyFilters = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        router.get(
            urls.index,
            {
                q: q.trim() || undefined,
                customer_id: customerId || undefined,
                source: source || undefined,
                payment_status: paymentStatus || undefined,
                invoice_status: invoiceStatus || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const resetFilters = () => {
        setQ('');
        setCustomerId('');
        setSource('');
        setPaymentStatus('');
        setInvoiceStatus('');
        router.get(urls.index, {}, { preserveState: true, replace: true });
    };

    return (
        <>
            <Head title="Archived Invoices" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Archived Invoices"
                    toolbar={
                        <Link
                            href={urls.active_index}
                            className="app-index-header-btn gap-1"
                        >
                            <ArrowLeft className="size-3.5" aria-hidden />
                            Back to Invoices
                        </Link>
                    }
                >
                    <AppIndexFilters onSubmit={applyFilters}>
                        <div className="w-full space-y-1 sm:w-40">
                            <Label htmlFor="archived-inv-q">
                                Search invoice no.
                            </Label>
                            <Input
                                id="archived-inv-q"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                className="h-9 w-52"
                            />
                        </div>
                        <div className="w-full min-w-[12rem] space-y-1 sm:w-52">
                            <SearchablePartySelect
                                id="archived-inv-customer"
                                name="customer_id"
                                label="Customer"
                                options={customerOptions}
                                searchUrl={urls.parties_options}
                                role="customer"
                                value={customerId}
                                onValueChange={setCustomerId}
                                emptyMessage="No eligible Customers in this branch."
                            />
                        </div>
                        <div className="w-full space-y-1 sm:w-40">
                            <Label htmlFor="archived-inv-source">Source</Label>
                            <select
                                id="archived-inv-source"
                                value={source}
                                onChange={(e) => setSource(e.target.value)}
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            >
                                <option value="">All sources</option>
                                {sourceOptions.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="w-full space-y-1 sm:w-40">
                            <Label htmlFor="archived-inv-payment-status">
                                Payment status
                            </Label>
                            <select
                                id="archived-inv-payment-status"
                                value={paymentStatus}
                                onChange={(e) =>
                                    setPaymentStatus(e.target.value)
                                }
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            >
                                <option value="">All</option>
                                <option value="unpaid">Unpaid</option>
                                <option value="partial">Partial</option>
                                <option value="paid">Paid</option>
                            </select>
                        </div>
                        <div className="w-full space-y-1 sm:w-40">
                            <Label htmlFor="archived-inv-invoice-status">
                                Invoice status
                            </Label>
                            <select
                                id="archived-inv-invoice-status"
                                value={invoiceStatus}
                                onChange={(e) =>
                                    setInvoiceStatus(e.target.value)
                                }
                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                            >
                                <option value="">All</option>
                                <option value="draft">Draft</option>
                                <option value="issued">Issued</option>
                                <option value="cancelled">Cancelled</option>
                                <option value="paid">Paid</option>
                            </select>
                        </div>
                        <div className="flex items-end gap-2">
                            <Button
                                type="submit"
                                size="sm"
                                className="h-9 gap-2"
                            >
                                <Filter className="size-4" />
                                Apply
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-9 gap-2"
                                onClick={resetFilters}
                            >
                                <RotateCcw className="size-4" />
                                Reset
                            </Button>
                        </div>
                    </AppIndexFilters>
                    <ResponsiveDataTable
                        caption="Archived invoices"
                        columns={columns}
                        rows={invoices.data}
                        rowKey={(row) => `${row.source}:${row.id}`}
                        emptyTitle="No archived invoices"
                        emptyDescription="Deleted customer invoices will appear here."
                        actions={(row) => (
                            <AppIconAction
                                icon={Eye}
                                label="View archived invoice"
                                href={row.urls.show}
                                variant="info"
                            />
                        )}
                    />
                    <TablePagination
                        baseUrl={urls.index}
                        meta={invoices.meta}
                        query={{
                            q: filters.q || undefined,
                            customer_id: filters.customer_id || undefined,
                            source: filters.source || undefined,
                            payment_status: filters.payment_status || undefined,
                            invoice_status: filters.invoice_status || undefined,
                        }}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
