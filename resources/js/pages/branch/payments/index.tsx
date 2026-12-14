import { Head } from '@inertiajs/react';
import { Eye, Printer } from 'lucide-react';
import { useMemo } from 'react';
import { AppIconAction } from '@/components/app-icon-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import {
    ResponsiveDataTable,
    type DataTableColumn,
} from '@/components/data-table';
import { MetricCard } from '@/components/ui/metric-card';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';

type PaymentRow = {
    id: string;
    payment_date: string | null;
    invoice_number: string | null;
    invoice_id: string;
    source: string;
    source_label: string;
    amount_received: string;
    tds_amount: string;
    settlement_amount: string;
    payment_mode: string | null;
    invoice_show_url: string | null;
    receipt_print_url?: string | null;
};

type Props = {
    payments: PaymentRow[];
};

export default function PaymentsIndex({ payments }: Props) {
    const settlementTotal = useMemo(
        () =>
            payments.reduce(
                (sum, row) => sum + Number.parseFloat(row.settlement_amount),
                0,
            ),
        [payments],
    );

    const columns = useMemo<DataTableColumn<PaymentRow>[]>(
        () => [
            {
                id: 'date',
                header: 'Date',
                priority: 0,
                cell: (row) => formatDisplayDate(row.payment_date),
            },
            {
                id: 'invoice',
                header: 'Invoice',
                priority: 1,
                cell: (row) => row.invoice_number ?? '—',
            },
            {
                id: 'source',
                header: 'Source',
                priority: 2,
                cell: (row) => row.source_label,
            },
            {
                id: 'received',
                header: 'Received',
                priority: 2,
                align: 'right',
                cell: (row) => formatAmount(row.amount_received),
            },
            {
                id: 'tds',
                header: 'TDS',
                priority: 2,
                align: 'right',
                cell: (row) => formatAmount(row.tds_amount),
            },
            {
                id: 'settlement',
                header: 'Settlement',
                priority: 1,
                align: 'right',
                cell: (row) => formatAmount(row.settlement_amount),
            },
            {
                id: 'mode',
                header: 'Mode',
                priority: 3,
                cell: (row) => row.payment_mode ?? '—',
            },
        ],
        [],
    );

    return (
        <>
            <Head title="Receipts" />
            <AppIndexPage>
                <AppIndexListCard title="Receipts">
                    <div className="grid w-full gap-3 border-b border-[#e5e7eb] bg-[#f8fafc] px-3 py-2.5 sm:grid-cols-2 sm:px-4 lg:grid-cols-3">
                        <MetricCard
                            label="Payments"
                            value={payments.length}
                            tone="blue"
                        />
                        <MetricCard
                            label="Settlement total"
                            value={
                                Number.isFinite(settlementTotal)
                                    ? formatAmount(settlementTotal)
                                    : '—'
                            }
                            tone="green"
                        />
                    </div>
                    {payments.length >= 200 ? (
                        <p className="border-b border-[#e5e7eb] px-4 py-2 text-xs text-muted-foreground">
                            Showing {payments.length} payments (max 200)
                        </p>
                    ) : null}
                    <ResponsiveDataTable
                        caption="Invoice payments"
                        columns={columns}
                        rows={payments}
                        rowKey={(row) => row.id}
                        emptyTitle="No payments recorded"
                        emptyDescription="Record a payment from a customer invoice."
                        actions={(row) => (
                            <div className="flex items-center gap-1">
                                <AppIconAction
                                    icon={Eye}
                                    label="View invoice"
                                    href={
                                        row.invoice_show_url ??
                                        `/trip-invoices/${row.invoice_id}`
                                    }
                                    variant="info"
                                />
                                {row.receipt_print_url ? (
                                    <AppIconAction
                                        icon={Printer}
                                        label="Print receipt"
                                        href={row.receipt_print_url}
                                        variant="outline"
                                    />
                                ) : null}
                            </div>
                        )}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
