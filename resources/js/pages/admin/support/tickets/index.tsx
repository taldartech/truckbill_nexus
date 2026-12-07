import { Form, Head, Link, usePage } from '@inertiajs/react';
import { Eye } from 'lucide-react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import { PageShell } from '@/components/page-shell';
import { Label } from '@/components/ui/label';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type TicketRow = {
    id: string;
    ticket_number: string;
    subject: string;
    status: string;
    priority: string;
    company_name: string | null;
    category: string | null;
    assignee: string | null;
    show_url: string;
};

type Props = {
    filters: { status: string };
    statuses: string[];
    tickets: {
        data: TicketRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
    urls: { index: string; assigned: string };
};

const selectClass =
    'flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';

export default function AdminSupportTicketsIndex({
    filters,
    statuses,
    tickets,
    urls,
}: Props) {
    const { flash } = usePage<{
        flash?: { success?: string | null };
    }>().props;

    return (
        <>
            <Head title="Platform Support Tickets" />
            <PageShell
                title="All Tickets"
                description="Customer platform support queue (distinct from legacy CRM tickets)."
                actions={
                    <Link
                        href={urls.assigned}
                        className="text-sm font-medium text-primary hover:underline"
                    >
                        Assigned to me
                    </Link>
                }
            >
                <PortalFlashBanner message={flash?.success} />
                <Form
                    method="get"
                    action={urls.index}
                    className="mb-4 max-w-xs"
                >
                    <Label htmlFor="status">Status</Label>
                    <select
                        id="status"
                        name="status"
                        className={selectClass}
                        defaultValue={filters.status}
                        onChange={(event) =>
                            event.currentTarget.form?.requestSubmit()
                        }
                    >
                        <option value="all">All</option>
                        {statuses.map((status) => (
                            <option key={status} value={status}>
                                {status}
                            </option>
                        ))}
                    </select>
                </Form>
                <div className="overflow-hidden rounded-lg border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/40 text-left">
                            <tr>
                                <th className="px-4 py-3">Ticket</th>
                                <th className="px-4 py-3">Company</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody>
                            {tickets.data.map((ticket) => (
                                <tr key={ticket.id} className="border-t">
                                    <td className="px-4 py-3">
                                        <div className="font-medium">
                                            {ticket.ticket_number}
                                        </div>
                                        <div className="text-muted-foreground">
                                            {ticket.subject}
                                        </div>
                                    </td>
                                    <td className="px-4 py-3">
                                        {ticket.company_name}
                                    </td>
                                    <td className="px-4 py-3">
                                        <WorkspaceStatusBadge
                                            status={ticket.status}
                                        />
                                    </td>
                                    <td className="px-4 py-3 text-right">
                                        <AppIconAction
                                            href={ticket.show_url}
                                            label="View ticket"
                                            icon={Eye}
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </PageShell>
        </>
    );
}
