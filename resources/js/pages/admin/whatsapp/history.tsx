import { Form, Head } from '@inertiajs/react';
import { WhatsAppHistoryTable } from '@/components/communications/whatsapp-history-table';
import type { WhatsAppMessagePage } from '@/components/communications/whatsapp-history-table';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { history } from '@/routes/admin/whatsapp';

type Props = {
    filters: { status?: string; company?: string; from?: string; to?: string };
    statuses: Array<{ value: string; label: string }>;
    messages: WhatsAppMessagePage;
};

export default function WhatsAppHistory({
    filters,
    statuses,
    messages,
}: Props) {
    return (
        <PageShell title="WhatsApp History">
            <Head title="WhatsApp History" />
            <Form
                {...history.form()}
                options={{ preserveState: true }}
                className="grid items-end gap-3 rounded-xl border bg-card p-4 sm:grid-cols-2 lg:grid-cols-5"
            >
                <div className="grid gap-1.5">
                    <Label htmlFor="history-company">Company</Label>
                    <Input
                        id="history-company"
                        name="company"
                        defaultValue={filters.company}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="history-status">Status</Label>
                    <select
                        id="history-status"
                        name="status"
                        defaultValue={filters.status ?? ''}
                        className="h-9 rounded-md border bg-background px-2 text-sm"
                    >
                        <option value="">All</option>
                        {statuses.map((status) => (
                            <option key={status.value} value={status.value}>
                                {status.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="history-from">From</Label>
                    <Input
                        id="history-from"
                        type="date"
                        name="from"
                        defaultValue={filters.from}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="history-to">To</Label>
                    <Input
                        id="history-to"
                        type="date"
                        name="to"
                        defaultValue={filters.to}
                    />
                </div>
                <Button type="submit" className="justify-self-start">
                    Apply
                </Button>
            </Form>
            <WhatsAppHistoryTable messages={messages} showCompany />
        </PageShell>
    );
}
