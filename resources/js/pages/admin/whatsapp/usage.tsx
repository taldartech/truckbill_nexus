import { Form, Head } from '@inertiajs/react';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usage } from '@/routes/admin/whatsapp';
import { formatDisplayDate } from '@/lib/dates';

type UsageRow = {
    label: string;
    category?: string | null;
    total: number | string;
    sent: number | string;
    delivered: number | string;
    failed: number | string;
    billable: number | string;
};

type Props = {
    filters: { from: string; to: string };
    byCompany: UsageRow[];
    byDate: UsageRow[];
};

export default function WhatsAppUsage({ filters, byCompany, byDate }: Props) {
    return (
        <PageShell
            title="WhatsApp Usage"
            description="Billable counts come from Meta. Prices are not calculated here."
        >
            <Head title="WhatsApp Usage" />
            <Form
                {...usage.form()}
                options={{ preserveState: true }}
                className="flex flex-wrap items-end gap-3 rounded-xl border bg-card p-4"
            >
                {({ errors }) => (
                    <>
                        <div className="grid gap-1.5">
                            <Label htmlFor="usage-from">From</Label>
                            <Input
                                id="usage-from"
                                type="date"
                                name="from"
                                defaultValue={filters.from}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="usage-to">To</Label>
                            <Input
                                id="usage-to"
                                type="date"
                                name="to"
                                defaultValue={filters.to}
                            />
                        </div>
                        <Button type="submit">Apply</Button>
                        {errors.to && (
                            <p
                                role="alert"
                                className="w-full text-xs text-destructive"
                            >
                                {errors.to}
                            </p>
                        )}
                    </>
                )}
            </Form>
            <UsageTable title="By company" rows={byCompany} />
            <UsageTable title="By date" rows={byDate} />
        </PageShell>
    );
}

function UsageTable({ title, rows }: { title: string; rows: UsageRow[] }) {
    return (
        <section className="overflow-x-auto rounded-xl border bg-card">
            <h2 className="px-4 pt-4 text-sm font-semibold">{title}</h2>
            {rows.length === 0 ? (
                <p className="p-4 text-sm text-muted-foreground">
                    No messages in this period.
                </p>
            ) : (
                <table className="mt-2 w-full min-w-[560px] text-left text-sm">
                    <thead className="border-b text-xs text-muted-foreground">
                        <tr>
                            <th className="px-4 py-2 font-medium">
                                {title === 'By date' ? 'Date' : 'Company'}
                            </th>
                            <th className="px-4 py-2 text-right font-medium">
                                Requested
                            </th>
                            <th className="px-4 py-2 text-right font-medium">
                                Sent
                            </th>
                            <th className="px-4 py-2 text-right font-medium">
                                Delivered
                            </th>
                            <th className="px-4 py-2 text-right font-medium">
                                Failed
                            </th>
                            <th className="px-4 py-2 text-right font-medium">
                                Billable
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {rows.map((row) => (
                            <tr key={`${row.label}-${row.category ?? ''}`}>
                                <td className="px-4 py-2.5">
                                    {title === 'By date'
                                        ? formatDisplayDate(row.label)
                                        : row.label}
                                    {row.category && (
                                        <span className="text-muted-foreground">
                                            {' '}
                                            · {row.category.toLowerCase()}
                                        </span>
                                    )}
                                </td>
                                {[
                                    row.total,
                                    row.sent,
                                    row.delivered,
                                    row.failed,
                                    row.billable,
                                ].map((value, index) => (
                                    <td
                                        key={index}
                                        className="px-4 py-2.5 text-right tabular-nums"
                                    >
                                        {Number(value)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </section>
    );
}
