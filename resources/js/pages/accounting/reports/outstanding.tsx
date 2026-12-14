import { Head, Link, router } from '@inertiajs/react';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import {
    AccountingReportExportActions,
    type AccountingReportExportUrls,
} from '@/components/accounting/accounting-report-export-actions';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';

type DebtorsAging = {
    as_of: string;
    customers: Array<{
        customer_id: string;
        customer_name: string;
        bucket_0_30: string;
        bucket_31_60: string;
        bucket_61_90: string;
        bucket_90_plus: string;
        total_pending: string;
        has_msme_alert: boolean;
        msme_overdue_amount: string;
    }>;
    totals: {
        total_receivables: string;
        total_0_30: string;
        total_31_60: string;
        total_61_90: string;
        total_90_plus: string;
        total_msme_overdue: string;
        msme_alert_customers_count: number;
    };
};

type Gstr1Row = {
    invoice_number: string;
    invoice_date: string;
    customer_name: string;
    customer_gstin: string;
    taxable_value: string;
    cgst: string;
    sgst: string;
    igst: string;
    total_tax: string;
    invoice_value: string;
    reverse_charge: string;
};

type Gstr1Summary = {
    from_date: string;
    to_date: string;
    table_4a: Gstr1Row[];
    table_4b: Gstr1Row[];
    totals: {
        table_4a_taxable: string;
        table_4a_tax: string;
        table_4b_taxable: string;
        table_4b_tax: string;
    };
};

type Props = {
    title?: string;
    filters: { as_of: string | null };
    rows: Array<{
        ledger_id: string;
        ledger_name: string;
        debit: string;
        credit: string;
        net: string;
        side: string;
    }>;
    debtors_aging?: DebtorsAging | null;
    gstr1?: Gstr1Summary | null;
    kind?: string;
    urls: { index: string; tds_periods?: string };
    export_urls: AccountingReportExportUrls;
};

export default function AccountingOutstanding({
    title = 'Outstanding Control Accounts',
    filters,
    rows,
    debtors_aging,
    gstr1,
    kind,
    urls,
    export_urls,
}: Props) {
    return (
        <>
            <Head title={title} />
            <AppIndexPage>
                <AppIndexListCard
                    title={title}
                    toolbar={
                        <div className="flex flex-wrap items-center gap-2">
                            <AccountingReportExportActions
                                exportUrls={export_urls}
                            />
                            {kind === 'tax' && urls.tds_periods ? (
                                <Button asChild size="sm" variant="outline">
                                    <Link href={urls.tds_periods}>
                                        TDS Periods
                                    </Link>
                                </Button>
                            ) : null}
                            <AccountingBackAction />
                        </div>
                    }
                >
                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            router.get(
                                urls.index,
                                {
                                    as_of:
                                        (
                                            form.elements.namedItem(
                                                'as_of',
                                            ) as HTMLInputElement
                                        ).value || undefined,
                                },
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="space-y-1">
                            <Label htmlFor="as_of">As of</Label>
                            <Input
                                id="as_of"
                                name="as_of"
                                type="date"
                                defaultValue={filters.as_of ?? ''}
                            />
                        </div>
                        <Button type="submit" variant="outline" size="sm">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[720px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Ledger
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Closing Dr
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Closing Cr
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Net
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row) => (
                                    <tr
                                        key={row.ledger_id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-3 py-2 font-medium">
                                            {row.ledger_name}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(row.debit)}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(row.credit)}
                                        </td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(row.net)} {row.side}
                                        </td>
                                    </tr>
                                ))}
                                {rows.length === 0 ? (
                                    <tr>
                                        <td
                                            className="px-3 py-6 text-muted-foreground"
                                            colSpan={4}
                                        >
                                            No balances for this enquiry.
                                        </td>
                                    </tr>
                                ) : null}
                            </tbody>
                        </table>
                    </div>

                    {debtors_aging ? (
                        <div className="space-y-3 border-t p-4">
                            <div className="flex flex-wrap items-center justify-between gap-2 text-sm font-semibold">
                                <span>
                                    Debtors Aging Report (As of{' '}
                                    {debtors_aging.as_of})
                                </span>
                                <span>
                                    Receivables:{' '}
                                    {formatAmount(
                                        debtors_aging.totals.total_receivables,
                                    )}{' '}
                                    · MSME &gt;45d Overdue:{' '}
                                    {formatAmount(
                                        debtors_aging.totals.total_msme_overdue,
                                    )}{' '}
                                    (
                                    {
                                        debtors_aging.totals
                                            .msme_alert_customers_count
                                    }
                                    )
                                </span>
                            </div>
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[720px] text-left text-sm">
                                    <thead className="border-b text-muted-foreground">
                                        <tr>
                                            <th className="py-1.5 font-medium">
                                                Customer
                                            </th>
                                            <th className="py-1.5 text-right font-medium">
                                                0–30d
                                            </th>
                                            <th className="py-1.5 text-right font-medium">
                                                31–60d
                                            </th>
                                            <th className="py-1.5 text-right font-medium">
                                                61–90d
                                            </th>
                                            <th className="py-1.5 text-right font-medium">
                                                90+d
                                            </th>
                                            <th className="py-1.5 text-right font-medium">
                                                Total Pending
                                            </th>
                                            <th className="py-1.5 font-medium">
                                                MSME Status
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {debtors_aging.customers.map((c) => (
                                            <tr
                                                key={c.customer_id}
                                                className="border-b last:border-0"
                                            >
                                                <td className="py-1.5 font-medium">
                                                    {c.customer_name}
                                                </td>
                                                <td className="py-1.5 text-right tabular-nums">
                                                    {formatAmount(
                                                        c.bucket_0_30,
                                                    )}
                                                </td>
                                                <td className="py-1.5 text-right tabular-nums">
                                                    {formatAmount(
                                                        c.bucket_31_60,
                                                    )}
                                                </td>
                                                <td className="py-1.5 text-right tabular-nums">
                                                    {formatAmount(
                                                        c.bucket_61_90,
                                                    )}
                                                </td>
                                                <td className="py-1.5 text-right tabular-nums">
                                                    {formatAmount(
                                                        c.bucket_90_plus,
                                                    )}
                                                </td>
                                                <td className="py-1.5 text-right tabular-nums">
                                                    {formatAmount(
                                                        c.total_pending,
                                                    )}
                                                </td>
                                                <td className="py-1.5">
                                                    {c.has_msme_alert
                                                        ? `Alert (${formatAmount(c.msme_overdue_amount)})`
                                                        : 'Within 45d'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    ) : null}

                    {gstr1 ? (
                        <div className="space-y-4 border-t p-4">
                            <div className="text-sm font-semibold">
                                GSTR-1 Outward Supplies ({gstr1.from_date} to{' '}
                                {gstr1.to_date})
                            </div>
                            <div className="space-y-2">
                                <div className="text-xs font-medium text-muted-foreground uppercase">
                                    Table 4A — Forward Charge (FCM) · Taxable{' '}
                                    {gstr1.totals.table_4a_taxable} · Tax{' '}
                                    {gstr1.totals.table_4a_tax}
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[720px] text-left text-sm">
                                        <thead className="border-b text-muted-foreground">
                                            <tr>
                                                <th className="py-1.5 font-medium">
                                                    Invoice
                                                </th>
                                                <th className="py-1.5 font-medium">
                                                    Customer
                                                </th>
                                                <th className="py-1.5 font-medium">
                                                    GSTIN
                                                </th>
                                                <th className="py-1.5 text-right font-medium">
                                                    Taxable
                                                </th>
                                                <th className="py-1.5 text-right font-medium">
                                                    Tax
                                                </th>
                                                <th className="py-1.5 text-right font-medium">
                                                    Invoice Value
                                                </th>
                                                <th className="py-1.5 text-right font-medium">
                                                    RCM
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {gstr1.table_4a.map((inv, idx) => (
                                                <tr
                                                    key={idx}
                                                    className="border-b last:border-0"
                                                >
                                                    <td className="py-1.5">
                                                        {inv.invoice_number}
                                                    </td>
                                                    <td className="py-1.5">
                                                        {inv.customer_name}
                                                    </td>
                                                    <td className="py-1.5">
                                                        {inv.customer_gstin ||
                                                            '—'}
                                                    </td>
                                                    <td className="py-1.5 text-right tabular-nums">
                                                        {formatAmount(
                                                            inv.taxable_value,
                                                        )}
                                                    </td>
                                                    <td className="py-1.5 text-right tabular-nums">
                                                        {formatAmount(
                                                            inv.total_tax,
                                                        )}
                                                    </td>
                                                    <td className="py-1.5 text-right tabular-nums">
                                                        {formatAmount(
                                                            inv.invoice_value,
                                                        )}
                                                    </td>
                                                    <td className="py-1.5 text-right tabular-nums">
                                                        {formatAmount(
                                                            inv.reverse_charge,
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div className="space-y-2">
                                <div className="text-xs font-medium text-muted-foreground uppercase">
                                    Table 4B — Reverse Charge (RCM) · Taxable{' '}
                                    {gstr1.totals.table_4b_taxable}
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[720px] text-left text-sm">
                                        <thead className="border-b text-muted-foreground">
                                            <tr>
                                                <th className="py-1.5 font-medium">
                                                    Invoice
                                                </th>
                                                <th className="py-1.5 font-medium">
                                                    Customer
                                                </th>
                                                <th className="py-1.5 font-medium">
                                                    GSTIN
                                                </th>
                                                <th className="py-1.5 text-right font-medium">
                                                    Taxable
                                                </th>
                                                <th className="py-1.5 text-right font-medium">
                                                    Tax
                                                </th>
                                                <th className="py-1.5 text-right font-medium">
                                                    Invoice Value
                                                </th>
                                                <th className="py-1.5 text-right font-medium">
                                                    RCM
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {gstr1.table_4b.map((inv, idx) => (
                                                <tr
                                                    key={idx}
                                                    className="border-b last:border-0"
                                                >
                                                    <td className="py-1.5">
                                                        {inv.invoice_number}
                                                    </td>
                                                    <td className="py-1.5">
                                                        {inv.customer_name}
                                                    </td>
                                                    <td className="py-1.5">
                                                        {inv.customer_gstin ||
                                                            '—'}
                                                    </td>
                                                    <td className="py-1.5 text-right tabular-nums">
                                                        {formatAmount(
                                                            inv.taxable_value,
                                                        )}
                                                    </td>
                                                    <td className="py-1.5 text-right tabular-nums">
                                                        {formatAmount(
                                                            inv.total_tax,
                                                        )}
                                                    </td>
                                                    <td className="py-1.5 text-right tabular-nums">
                                                        {formatAmount(
                                                            inv.invoice_value,
                                                        )}
                                                    </td>
                                                    <td className="py-1.5 text-right tabular-nums">
                                                        {formatAmount(
                                                            inv.reverse_charge,
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    ) : null}
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
