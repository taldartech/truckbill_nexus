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

type Row = {
    date: string;
    voucher_type: string;
    voucher_number: string;
    particulars: string;
    debit: string;
    credit: string;
    balance: string;
    balance_side: string;
};

type Props = {
    title: string;
    ledgerName: string;
    ledgers: Array<{ id: string; name: string }>;
    filters: {
        from_date: string | null;
        to_date: string | null;
        ledger_id: string | null;
    };
    opening_debit: string;
    opening_credit: string;
    closing_debit: string;
    closing_credit: string;
    rows: Row[];
    urls: { index: string };
    export_urls: AccountingReportExportUrls;
};

export default function AccountingCashBankBook({
    title,
    ledgerName,
    ledgers,
    filters,
    opening_debit,
    opening_credit,
    closing_debit,
    closing_credit,
    rows,
    urls,
    export_urls,
}: Props) {
    return (
        <>
            <Head title={title} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`${title} · ${ledgerName}`}
                    toolbar={
                        <>
                            <AccountingReportExportActions
                                exportUrls={export_urls}
                            />
                            <AccountingBackAction />
                        </>
                    }
                >
                    <AppIndexFilters
                        onSubmit={(event) => {
                            event.preventDefault();
                            const form = event.currentTarget;
                            router.get(
                                urls.index,
                                {
                                    ledger_id:
                                        (
                                            form.elements.namedItem(
                                                'ledger_id',
                                            ) as HTMLSelectElement
                                        ).value || undefined,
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
                                },
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="space-y-1">
                            <Label htmlFor="ledger_id">Account</Label>
                            <select
                                id="ledger_id"
                                name="ledger_id"
                                defaultValue={filters.ledger_id ?? ''}
                                className="flex h-9 min-w-48 rounded-md border border-input bg-background px-3 text-sm"
                            >
                                <option value="">All accounts</option>
                                {ledgers.map((ledger) => (
                                    <option key={ledger.id} value={ledger.id}>
                                        {ledger.name}
                                    </option>
                                ))}
                            </select>
                        </div>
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
                        <Button type="submit" variant="outline" size="sm">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="border-b px-4 py-2 text-sm">
                        Opening Dr {formatAmount(opening_debit)} · Opening Cr{' '}
                        {formatAmount(opening_credit)} · Closing Dr{' '}
                        {formatAmount(closing_debit)} · Closing Cr{' '}
                        {formatAmount(closing_credit)}
                    </div>

                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[840px] text-left text-sm">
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
                                {rows.map((row, index) => (
                                    <tr
                                        key={`${row.voucher_number}-${index}`}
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
                                ))}
                                {rows.length === 0 ? (
                                    <tr>
                                        <td
                                            className="px-3 py-6 text-muted-foreground"
                                            colSpan={6}
                                        >
                                            No movements in this period.
                                        </td>
                                    </tr>
                                ) : null}
                            </tbody>
                        </table>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
