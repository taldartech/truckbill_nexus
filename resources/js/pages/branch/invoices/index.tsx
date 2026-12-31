import { Head, Link, router } from '@inertiajs/react';
import { Archive, Eye, FileText, Filter, Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { ConfirmationDialog } from '@/components/form-confirmation/confirmation-dialog';
import { FinancialValue } from '@/components/form-confirmation/confirmation-financials';
import {
    ConfirmationErrorSummary,
    ConfirmationInfoGrid,
    ConfirmationNotice,
    ConfirmationSection,
} from '@/components/form-confirmation/confirmation-layout';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { SearchablePartySelect } from '@/components/searchable-party-select';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { TablePagination } from '@/components/table-pagination';
import { formatAmount } from '@/lib/display-format';

type InvoiceRow = {
    id: string;
    source: string;
    source_label: string;
    invoice_number: string;
    manual_invoice_number?: string | null;
    invoice_date: string | null;
    due_date?: string | null;
    billing_customer_name: string | null;
    lr_numbers: string[];
    invoice_status: string;
    payment_status: string;
    invoice_total: string;
    paid_amount?: string | null;
    balance_due: string;
    can_delete?: boolean;
    urls: { show: string; destroy?: string | null };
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
        can_create_own_fleet: boolean;
        can_create_broker: boolean;
        can_create_partload?: boolean;
        can_view_freight: boolean;
    };
    sourceOptions: Array<{ value: string; label: string }>;
    customerOptions: Array<{ id: string; name: string }>;
    invoices: {
        data: InvoiceRow[];
        meta: {
            current_page: number;
            last_page: number;
            total: number;
            per_page?: number;
        };
    };
    urls: {
        index: string;
        archived?: string | null;
        create: string | null;
        create_partload: string | null;
        create_custom?: string | null;
        parties_options?: string;
    };
    sampleBanner?: string | null;
};

export default function CustomerInvoicesIndex({
    filters,
    permissions,
    sourceOptions,
    customerOptions,
    invoices,
    urls,
    sampleBanner,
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
    const [deleteTarget, setDeleteTarget] = useState<InvoiceRow | null>(null);

    const canCreate =
        permissions.can_create_own_fleet ||
        permissions.can_create_broker ||
        Boolean(permissions.can_create_partload);

    const applyFilters = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        router.get(
            urls.index,
            {
                q: q || undefined,
                customer_id: customerId || undefined,
                source: source || undefined,
                payment_status: paymentStatus || undefined,
                invoice_status: invoiceStatus || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const columns = useMemo<DataTableColumn<InvoiceRow>[]>(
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
                id: 'lrs',
                header: 'LR refs',
                priority: 2,
                className: 'max-w-[14rem] truncate',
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
                id: 'paid',
                header: 'Paid',
                priority: 2,
                className: 'whitespace-nowrap tabular-nums',
                cell: (row) =>
                    permissions.can_view_freight && row.paid_amount
                        ? formatAmount(row.paid_amount)
                        : '—',
            },
            {
                id: 'balance',
                header: 'Balance',
                priority: 2,
                className: 'whitespace-nowrap tabular-nums',
                cell: (row) =>
                    permissions.can_view_freight
                        ? formatAmount(row.balance_due)
                        : '—',
            },
            {
                id: 'status',
                header: 'Status',
                priority: 3,
                className: 'whitespace-nowrap capitalize',
                cell: (row) => `${row.invoice_status} / ${row.payment_status}`,
            },
        ],
        [permissions.can_view_freight],
    );

    return (
        <>
            <Head title="Customer Invoices" />
            <AppIndexPage>
                {sampleBanner ? (
                    <p className="mb-3 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        {sampleBanner}
                    </p>
                ) : null}
                <AppIndexListCard
                    title="Invoices"
                    toolbar={
                        <>
                            {urls.archived ? (
                                <Link
                                    href={urls.archived}
                                    className="app-index-header-btn gap-1"
                                    data-testid="archived-invoices-link"
                                >
                                    <Archive className="size-3.5" aria-hidden />
                                    Archived
                                </Link>
                            ) : null}
                            {canCreate &&
                            permissions.can_create_broker &&
                            urls.create_custom ? (
                                <Link
                                    href={urls.create_custom}
                                    className="app-index-header-btn gap-1"
                                >
                                    <Plus className="size-3.5" aria-hidden />
                                    Custom invoice
                                </Link>
                            ) : null}
                            {canCreate && urls.create ? (
                                <Link
                                    href={urls.create}
                                    className="app-index-header-btn gap-1"
                                >
                                    <Plus className="size-3.5" aria-hidden />
                                    Create invoice
                                </Link>
                            ) : null}
                        </>
                    }
                >
                    <AppIndexFilters onSubmit={applyFilters}>
                        <div className="w-full space-y-1 sm:w-40">
                            <Label htmlFor="q">Search invoice no.</Label>
                            <Input
                                id="q"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                            />
                        </div>
                        <div className="w-full min-w-[12rem] space-y-1 sm:w-52">
                            <SearchablePartySelect
                                id="customer_id"
                                name="customer_id"
                                label="Customer"
                                options={customerOptions}
                                searchUrl={urls.parties_options}
                                role="customer"
                                value={customerId}
                                onValueChange={setCustomerId}
                                emptyMessage="No eligible Customers in this branch."
                                className="flex flex-col gap-0.5 space-y-0"
                            />
                        </div>
                        <div className="w-full space-y-1 sm:w-40">
                            <Label htmlFor="source">Source</Label>
                            <select
                                id="source"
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
                            <Label htmlFor="payment_status">
                                Payment status
                            </Label>
                            <select
                                id="payment_status"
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
                            <Label htmlFor="invoice_status">
                                Invoice status
                            </Label>
                            <select
                                id="invoice_status"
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
                        <div className="flex items-end">
                            <Button
                                type="submit"
                                size="sm"
                                className="h-9 gap-2"
                            >
                                <Filter className="size-4" />
                                Apply
                            </Button>
                        </div>
                    </AppIndexFilters>
                    <ResponsiveDataTable
                        caption="Customer invoices"
                        columns={columns}
                        rows={invoices.data}
                        rowKey={(row) => `${row.source}:${row.id}`}
                        emptyTitle="No customer invoices"
                        emptyDescription="Create an invoice from eligible lorry receipts."
                        actions={(row) => (
                            <div className="flex items-center justify-end gap-1.5">
                                <AppIconAction
                                    icon={Eye}
                                    label="View invoice"
                                    href={row.urls.show}
                                    variant="info"
                                />
                                {row.can_delete && row.urls.destroy ? (
                                    <AppIconAction
                                        icon={Trash2}
                                        label={`Delete invoice ${row.invoice_number}`}
                                        tooltip="Delete invoice"
                                        onClick={() => setDeleteTarget(row)}
                                        variant="destructive"
                                        data-testid={`delete-invoice-${row.source}-${row.id}`}
                                    />
                                ) : null}
                            </div>
                        )}
                    />
                    <TablePagination
                        baseUrl={urls.index}
                        meta={invoices.meta}
                        query={{
                            q: q || undefined,
                            customer_id: customerId || undefined,
                            source: source || undefined,
                            payment_status: paymentStatus || undefined,
                            invoice_status: invoiceStatus || undefined,
                        }}
                    />
                </AppIndexListCard>
            </AppIndexPage>
            {deleteTarget && deleteTarget.urls.destroy ? (
                <InvoiceDeleteDialog
                    invoice={deleteTarget}
                    destroyUrl={deleteTarget.urls.destroy}
                    canViewFreight={permissions.can_view_freight}
                    onClose={() => setDeleteTarget(null)}
                />
            ) : null}
        </>
    );
}

function InvoiceDeleteDialog({
    invoice,
    destroyUrl,
    canViewFreight,
    onClose,
}: {
    invoice: InvoiceRow;
    destroyUrl: string;
    canViewFreight: boolean;
    onClose: () => void;
}) {
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const remarkError = errors.delete_remark ?? null;
    const otherErrors = Object.entries(errors)
        .filter(([key]) => key !== 'delete_remark')
        .map(([, message]) => message);

    const confirm = (remark?: string) => {
        router.delete(destroyUrl, {
            data: { delete_remark: remark ?? '' },
            preserveScroll: true,
            onStart: () => {
                setProcessing(true);
                setErrors({});
            },
            onSuccess: onClose,
            onError: (visitErrors: Record<string, string>) =>
                setErrors(visitErrors),
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <ConfirmationDialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            tone="delete"
            size="medium"
            title={`Delete Invoice ${invoice.invoice_number}?`}
            processing={processing}
            reason={{
                label: 'Delete remark',
                placeholder: 'Reason recorded in the audit history',
                error: remarkError,
            }}
            error={
                otherErrors.length > 0 ? (
                    <ConfirmationErrorSummary
                        subject="The invoice"
                        errors={[...new Set(otherErrors)]}
                    />
                ) : undefined
            }
            onConfirm={confirm}
        >
            <ConfirmationSection
                title="Invoice"
                icon={FileText}
                tone="destructive"
            >
                <ConfirmationInfoGrid
                    columns={3}
                    items={[
                        { label: 'Invoice No.', value: invoice.invoice_number },
                        {
                            label: 'Manual Invoice No.',
                            value: invoice.manual_invoice_number ?? null,
                        },
                        { label: 'Source', value: invoice.source_label },
                        { label: 'Invoice Date', value: invoice.invoice_date },
                        {
                            label: 'Billing Customer',
                            value: invoice.billing_customer_name,
                        },
                        {
                            label: 'Bilties',
                            value:
                                invoice.lr_numbers.length > 0
                                    ? invoice.lr_numbers.join(', ')
                                    : null,
                        },
                        {
                            label: 'Invoice Total',
                            value: canViewFreight ? (
                                <FinancialValue
                                    value={invoice.invoice_total}
                                    role="total"
                                />
                            ) : (
                                '—'
                            ),
                        },
                    ]}
                />
            </ConfirmationSection>
            <ConfirmationNotice
                tone="danger"
                title="What happens next"
                testId="unified-invoice-delete-consequences"
                items={[
                    'The invoice is removed from active billing; audit history keeps the record and remark.',
                    'Linked Bilties become available for invoicing again (except custom Broker invoices).',
                    'Only the single latest unpaid invoice across Broker, OwnFleet, and Partload can be deleted.',
                ]}
            />
        </ConfirmationDialog>
    );
}
