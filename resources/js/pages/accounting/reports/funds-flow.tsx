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

type FlowRow = {
    ledger_id: string;
    ledger_name: string;
    amount: string;
};

type Props = {
    filters: { from_date: string; to_date: string };
    report: {
        sources: FlowRow[];
        applications: FlowRow[];
        total_sources: string;
        total_applications: string;
        net_profit: string;
        balanced: boolean;
    };
    urls: { index: string };
    export_urls: AccountingReportExportUrls;
};

export default function AccountingFundsFlow({
    filters,
    report,
    urls,
    export_urls,
}: Props) {
    return (
        <>
            <Head title="Funds Flow Statement" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Funds Flow Statement"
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
                        <Button type="submit" size="sm" variant="outline">
                            Apply
                        </Button>
                    </AppIndexFilters>

                    <p className="border-b px-4 py-2 text-sm">
                        Net profit{' '}
                        <span className="font-medium tabular-nums">
                            {formatAmount(report.net_profit)}
                        </span>
                        {' · '}
                        {report.balanced ? (
                            <span className="text-emerald-700">Balanced</span>
                        ) : (
                            <span className="text-destructive">
                                Out of balance
                            </span>
                        )}
                    </p>

                    <div className="grid gap-6 md:grid-cols-2">
                        <div>
                            <h3 className="mb-2 text-sm font-medium">
                                Sources of Funds
                            </h3>
                            <table className="w-full text-left text-sm">
                                <thead className="border-b text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 font-medium">
                                            Particulars
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            Amount
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {report.sources.map((row) => (
                                        <tr
                                            key={row.ledger_id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2">
                                                {row.ledger_name}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatAmount(row.amount)}
                                            </td>
                                        </tr>
                                    ))}
                                    {report.sources.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={2}
                                                className="px-3 py-6 text-center text-muted-foreground"
                                            >
                                                No sources in this period.
                                            </td>
                                        </tr>
                                    ) : null}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-medium">
                                        <td className="px-3 py-2">Total</td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(report.total_sources)}
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        <div>
                            <h3 className="mb-2 text-sm font-medium">
                                Applications of Funds
                            </h3>
                            <table className="w-full text-left text-sm">
                                <thead className="border-b text-muted-foreground">
                                    <tr>
                                        <th className="px-3 py-2 font-medium">
                                            Particulars
                                        </th>
                                        <th className="px-3 py-2 text-right font-medium">
                                            Amount
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {report.applications.map((row) => (
                                        <tr
                                            key={row.ledger_id}
                                            className="border-b last:border-0"
                                        >
                                            <td className="px-3 py-2">
                                                {row.ledger_name}
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {formatAmount(row.amount)}
                                            </td>
                                        </tr>
                                    ))}
                                    {report.applications.length === 0 ? (
                                        <tr>
                                            <td
                                                colSpan={2}
                                                className="px-3 py-6 text-center text-muted-foreground"
                                            >
                                                No applications in this period.
                                            </td>
                                        </tr>
                                    ) : null}
                                </tbody>
                                <tfoot>
                                    <tr className="border-t font-medium">
                                        <td className="px-3 py-2">Total</td>
                                        <td className="px-3 py-2 text-right tabular-nums">
                                            {formatAmount(
                                                report.total_applications,
                                            )}
                                        </td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
