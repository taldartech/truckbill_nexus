import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { PageShell } from '@/components/page-shell';
import { Button } from '@/components/ui/button';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

type TicketRow = {
    id: string;
    ticket_number: string;
    subject: string;
    status: string;
    priority: string;
    company_name: string | null;
    category: string | null;
    created_at: string | null;
    show_url: string;
};

type Props = {
    tickets: {
        data: TicketRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
    links: { create: string };
};

export default function BranchSupportTicketsIndex({ tickets, links }: Props) {
    return (
        <>
            <Head title="My Support Tickets" />
            <PageShell
                title="My Support Tickets"
                description="Track platform support requests across your companies."
                actions={
                    <Button asChild>
                        <Link href={links.create}>
                            <Plus className="mr-2 h-4 w-4" />
                            Raise Ticket
                        </Link>
                    </Button>
                }
            >
                <div className="overflow-hidden rounded-lg border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/40 text-left">
                            <tr>
                                <th className="px-4 py-3">Ticket</th>
                                <th className="px-4 py-3">Company</th>
                                <th className="px-4 py-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            {tickets.data.map((ticket) => (
                                <tr key={ticket.id} className="border-t">
                                    <td className="px-4 py-3">
                                        <Link
                                            href={ticket.show_url}
                                            className="font-medium text-primary hover:underline"
                                        >
                                            {ticket.ticket_number}
                                        </Link>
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
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </PageShell>
        </>
    );
}
