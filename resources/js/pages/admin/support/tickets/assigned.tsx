import { Head, Link } from '@inertiajs/react';
import { PageShell } from '@/components/page-shell';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type TicketRow = {
    id: string;
    ticket_number: string;
    subject: string;
    status: string;
    priority: string;
    company_name: string | null;
    show_url: string;
};

type Props = {
    tickets: {
        data: TicketRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
    urls: { index: string };
};

export default function AdminSupportAssignedTickets({
    tickets,
    urls,
}: Props) {
    return (
        <>
            <Head title="Assigned Support Tickets" />
            <PageShell
                title="Assigned to Me"
                description="Open platform support tickets assigned to you."
                actions={
                    <Link
                        href={urls.index}
                        className="text-sm font-medium text-primary hover:underline"
                    >
                        All tickets
                    </Link>
                }
            >
                <div className="space-y-3">
                    {tickets.data.map((ticket) => (
                        <Link
                            key={ticket.id}
                            href={ticket.show_url}
                            className="block rounded-lg border p-4 hover:bg-muted/30"
                        >
                            <div className="flex items-center justify-between gap-3">
                                <div>
                                    <div className="font-medium">
                                        {ticket.ticket_number}
                                    </div>
                                    <div className="text-sm text-muted-foreground">
                                        {ticket.subject} · {ticket.company_name}
                                    </div>
                                </div>
                                <WorkspaceStatusBadge status={ticket.status} />
                            </div>
                        </Link>
                    ))}
                </div>
            </PageShell>
        </>
    );
}