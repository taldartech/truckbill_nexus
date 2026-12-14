import { Head, router } from '@inertiajs/react';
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

type BillToBill = {
    entity_type: string;
    unfiltered_count: number;
    total_count: number;
    total_billed: string;
    total_pending: string;
    bills: Array<{
        invoice_id: string;
        invoice_number: string;
        invoice_date: string | null;
        customer_name: string | null;
        invoice_total: string;
        balance_due: string;
        status: string;
    }>;
};

type Props = {
    filters: {
        from_date: string | null;
        to_date: string | null;
        q?: string | null;
    };
    ledger: { id: string; name: string };
    opening_debit: string;
    opening_credit: string;
    closing_debit: string;
    closing_credit: string;
    unfiltered_count?: number;
    is_filtered?: boolean;
    is_negative_cash?: boolean;
    bill_to_bill?: BillToBill | null;
    rows: Array<{
        date: string;
        voucher_type: string;
        voucher_number: string;
        particulars: string;
        debit: string;
        credit: string;
        balance: string;
        balance_side: string;
    }>;
    urls: { index: string; show: string };
    export_urls: AccountingReportExportUrls;
};

export default function AccountingLedgerShow({
    filters,
    ledger,
    opening_debit,
    opening_credit,
    closing_debit,
    closing_credit,
    unfiltered_count,
    is_negative_cash,
    bill_to_bill,
    rows,
    urls,
    export_urls,
}: Props) {
    return (
        <>
            <Head title={`Ledger · ${ledger.name}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Ledger · ${ledger.name}`}
                    toolbar={
                        <>
                            <AccountingReportExportActions
                                exportUrls={export_urls}
                            />
                            <AccountingBackAction
                                href={urls.index}
                                label="Back to Ledgers"
                            />
                        </>
                    }
                >
                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            router.get(
                                urls.show,
                                {
                                    from_date:
                                        (
                                            form.elements.namedItem(
                                                'from_date',
                                            ) as HTMLInputElement
                                        ).value || undefined,
                                    to_date:
                                        (
                                            form.elements.namedItem(
                                                'to_date',
                                            ) as HTMLInputElement
                                        ).value || undefined,
                                    q:
                                        (
                                            form.elements.namedItem(
                                                'q',
                                            ) as HTMLInputElement
                                        ).value || undefined,
                                },
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="space-y-1">
                            <Label htmlFor="from_date">From</Label>
                            <Input
                                id="from_date"
                                name="from_date"
                                type="date"
                                defaultValue={filters.from_date ?? ''}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="to_date">To</Label>
                            <Input
                                id="to_date"
                                name="to_date"
                                type="date"
                                defaultValue={filters.to_date ?? ''}
                            />
                        </div>
                        <div className="w-full space-y-1 sm:w-52">
                            <Label htmlFor="q">Search</Label>
                            <Input
                                id="q"
                                name="q"
                                type="search"
                                placeholder="Voucher, truck, LR, narration"
                                defaultValue={filters.q ?? ''}
                                className="h-9 w-52"
                            />
                        </div>
                        <Button type="submit" variant="outline" size="sm">
                            Apply
                        </Button>
                    </AppIndexFilters>
                    {is_negative_cash ? (
                        <div className="border-b bg-destructive/10 px-4 py-2 text-sm text-destructive">
                            Negative Cash Balance Alert (Cr{' '}
                            {formatAmount(closing_credit)}).
                        </div>
                    ) : null}
                    <div className="grid gap-3 border-b p-4 md:grid-cols-3">
                        <div>
                            Opening Dr {formatAmount(opening_debit)} / Cr{' '}
                            {formatAmount(opening_credit)}
                        </div>
                        <div>
                            Closing Dr {formatAmount(closing_debit)} / Cr{' '}
                            {formatAmount(closing_credit)}
                        </div>
                        {typeof unfiltered_count === 'number' ? (
                            <div className="text-muted-foreground">
                                Showing {rows.length} of {unfiltered_count}{' '}
                                entries
                            </div>
                        ) : null}
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[900px] text-left text-sm">
                            <thead className="border-b text-muted-foreground">
                                <tr>
                                    <th className="px-3 py-2 font-medium">
                                        Date
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Voucher
                                    </th>
                                    <th className="px-3 py-2 font-medium">
                                        Particulars
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Debit
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Credit
                                    </th>
                                    <th className="px-3 py-2 text-right font-medium">
                                        Balance
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={6}
                                            className="px-3 py-8 text-center text-muted-foreground"
                                        >
                                            No movements in this period.
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((row, index) => (
                                        <tr
                                            key={index}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2">
                                                {row.date}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.voucher_type}{' '}
                                                {row.voucher_number}
                                            </td>
                                            <td className="px-3 py-2">
                                                {row.particulars}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatAmount(row.debit)}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatAmount(row.credit)}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatAmount(row.balance)}{' '}
                                                {row.balance_side}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    {bill_to_bill ? (
                        <div className="border-t p-4">
                            <div className="mb-2 flex flex-wrap items-center justify-between gap-2 text-sm font-medium">
                                <span>
                                    Bill-to-Bill Outstandings (
                                    {bill_to_bill.total_count}/
                                    {bill_to_bill.unfiltered_count})
                                </span>
                                <span>
                                    Pending{' '}
                                    {formatAmount(bill_to_bill.total_pending)} /
                                    Billed{' '}
                                    {formatAmount(bill_to_bill.total_billed)}
                                </span>
                            </div>
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[600px] text-left text-sm">
                                    <thead className="border-b text-muted-foreground">
                                        <tr>
                                            <th className="py-1.5 font-medium">
                                                Invoice
                                            </th>
                                            <th className="py-1.5 font-medium">
                                                Date
                                            </th>
                                            <th className="py-1.5 text-right font-medium">
                                                Billed
                                            </th>
                                            <th className="py-1.5 text-right font-medium">
                                                Pending
                                            </th>
                                            <th className="py-1.5 font-medium">
                                                Status
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {bill_to_bill.bills.map((bill) => (
                                            <tr
                                                key={bill.invoice_id}
                                                className="border-b last:border-0"
                                            >
                                                <td className="py-1.5">
                                                    {bill.invoice_number}
                                                </td>
                                                <td className="py-1.5">
                                                    {bill.invoice_date}
                                                </td>
                                                <td className="py-1.5 text-right tabular-nums">
                                                    {formatAmount(
                                                        bill.invoice_total,
                                                    )}
                                                </td>
                                                <td className="py-1.5 text-right tabular-nums">
                                                    {formatAmount(
                                                        bill.balance_due,
                                                    )}
                                                </td>
                                                <td className="py-1.5">
                                                    {bill.status}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    ) : null}
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
