import { Form, Head, router } from '@inertiajs/react';
import { AccountingBackAction } from '@/components/accounting/accounting-back-action';
import {
    AccountingReportExportActions,
    type AccountingReportExportUrls,
} from '@/components/accounting/accounting-report-export-actions';
import { SearchableLedgerSelect } from '@/components/accounting/searchable-ledger-select';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatAmount } from '@/lib/display-format';
import { useState } from 'react';

type BrsRow = {
    line_id: string;
    voucher_id: string;
    date: string;
    voucher_number: string;
    voucher_type: string;
    particulars: string;
    debit: string;
    credit: string;
    reconciliation_date: string | null;
};

type StatementRow = {
    id: string;
    txn_date: string;
    narration: string | null;
    reference: string | null;
    debit_amount: string;
    credit_amount: string;
    match_status: string;
    matched_voucher_line_id: string | null;
};

type Props = {
    filters: {
        ledger_id: string;
        from_date: string;
        to_date: string;
        status: string;
    };
    bankLedgers: Array<{ id: string; name: string }>;
    reconciliation: {
        ledger_id: string;
        ledger_name: string;
        book_balance: string;
        uncleared_debits: string;
        uncleared_credits: string;
        bank_balance: string;
        rows: BrsRow[];
    };
    statementLines: StatementRow[];
    permissions: { can_import: boolean };
    urls: { index: string; clear: string; import: string };
    export_urls: AccountingReportExportUrls;
};

export default function AccountingBankReconciliation({
    filters,
    bankLedgers,
    reconciliation,
    statementLines,
    permissions,
    urls,
    export_urls,
}: Props) {
    const [ledgerId, setLedgerId] = useState(filters.ledger_id);

    return (
        <>
            <Head title="Bank Reconciliation Statement (BRS)" />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Bank Reconciliation Statement (BRS) · ${reconciliation.ledger_name}`}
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
                                    ledger_id: ledgerId || undefined,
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
                                    status:
                                        (
                                            form.elements.namedItem(
                                                'status',
                                            ) as HTMLSelectElement
                                        ).value || undefined,
                                },
                                { preserveState: true },
                            );
                        }}
                    >
                        <div className="min-w-[14rem] space-y-1">
                            <SearchableLedgerSelect
                                id="ledger_id"
                                name="ledger_id"
                                label="Bank Ledger"
                                ledgers={bankLedgers}
                                value={ledgerId}
                                onValueChange={setLedgerId}
                                placeholder="Search and select bank ledger..."
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="from_date">From</Label>
                            <Input
                                id="from_date"
                                name="from_date"
                                type="date"
                                defaultValue={filters.from_date}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="to_date">To</Label>
                            <Input
                                id="to_date"
                                name="to_date"
                                type="date"
                                defaultValue={filters.to_date}
                            />
                        </div>
                        <div className="space-y-1">
                            <Label htmlFor="status">Status</Label>
                            <select
                                id="status"
                                name="status"
                                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                                defaultValue={filters.status}
                            >
                                <option value="all">All</option>
                                <option value="uncleared">Uncleared</option>
                                <option value="cleared">Cleared</option>
                            </select>
                        </div>
                        <Button type="submit" variant="outline" size="sm">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <div className="space-y-4 p-4">
                        {permissions.can_import ? (
                            <Form
                                action={urls.import}
                                method="post"
                                encType="multipart/form-data"
                                className="grid gap-3 border-b pb-4 md:grid-cols-3"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="ledger_id"
                                            value={filters.ledger_id}
                                        />
                                        <div className="space-y-1 md:col-span-2">
                                            <Label htmlFor="statement">
                                                Import bank statement (CSV)
                                            </Label>
                                            <Input
                                                id="statement"
                                                name="statement"
                                                type="file"
                                                accept=".csv,text/csv"
                                                required
                                            />
                                            <p className="text-xs text-muted-foreground">
                                                Headers such as Date, Narration,
                                                Reference, Debit, Credit.
                                                Duplicate imports are rejected.
                                            </p>
                                            <InputError
                                                message={errors.statement}
                                            />
                                        </div>
                                        <div className="flex items-end">
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={processing}
                                            >
                                                Import &amp; Match
                                            </Button>
                                        </div>
                                    </>
                                )}
                            </Form>
                        ) : null}

                        <div className="grid gap-3 border-b pb-4 text-sm md:grid-cols-4">
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Balance as per Books
                                </div>
                                <div className="font-semibold">
                                    {formatAmount(reconciliation.book_balance)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Uncleared Receipts
                                </div>
                                <div className="font-semibold">
                                    {formatAmount(
                                        reconciliation.uncleared_debits,
                                    )}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Uncleared Payments
                                </div>
                                <div className="font-semibold">
                                    {formatAmount(
                                        reconciliation.uncleared_credits,
                                    )}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-muted-foreground">
                                    Balance as per Bank
                                </div>
                                <div className="font-semibold">
                                    {formatAmount(reconciliation.bank_balance)}
                                </div>
                            </div>
                        </div>

                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[780px] text-left text-sm">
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
                                        <th className="px-3 py-2 font-medium">
                                            Bank Date
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {reconciliation.rows.map((row) => (
                                        <tr
                                            key={row.line_id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2">
                                                {row.date}
                                            </td>
                                            <td className="px-3 py-2">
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
                                            <td className="px-3 py-2">
                                                {row.reconciliation_date ??
                                                    'Uncleared'}
                                            </td>
                                        </tr>
                                    ))}
                                    {reconciliation.rows.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={6}
                                                className="px-3 py-8 text-center text-muted-foreground"
                                            >
                                                No bank transactions in this
                                                period.
                                            </td>
                                        </tr>
                                    ) : null}
                                </tbody>
                            </table>
                        </div>

                        {statementLines.length > 0 ? (
                            <div className="mt-6">
                                <h3 className="mb-2 text-sm font-medium">
                                    Imported statement lines
                                </h3>
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[720px] text-left text-sm">
                                        <thead className="border-b text-muted-foreground">
                                            <tr>
                                                <th className="px-3 py-2 font-medium">
                                                    Date
                                                </th>
                                                <th className="px-3 py-2 font-medium">
                                                    Narration
                                                </th>
                                                <th className="px-3 py-2 font-medium">
                                                    Reference
                                                </th>
                                                <th className="px-3 py-2 text-right font-medium">
                                                    Debit
                                                </th>
                                                <th className="px-3 py-2 text-right font-medium">
                                                    Credit
                                                </th>
                                                <th className="px-3 py-2 font-medium">
                                                    Match
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {statementLines.map((line) => (
                                                <tr
                                                    key={line.id}
                                                    className="border-b last:border-0"
                                                >
                                                    <td className="px-3 py-2">
                                                        {line.txn_date}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {line.narration ?? '—'}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        {line.reference ?? '—'}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {formatAmount(
                                                            line.debit_amount,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {formatAmount(
                                                            line.credit_amount,
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 capitalize">
                                                        {line.match_status}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        ) : null}
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
