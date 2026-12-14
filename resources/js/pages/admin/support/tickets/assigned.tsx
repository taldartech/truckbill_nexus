import { Head, Link } from '@inertiajs/react';
import { Eye } from 'lucide-react';
import { AppIconAction } from '@/components/app-icon-action';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { TablePagination } from '@/components/table-pagination';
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

const assignedTicketsUrl = '/admin/support/tickets/assigned';

export default function AdminSupportAssignedTickets({ tickets, urls }: Props) {
    return (
        <>
            <Head title="Assigned Support Tickets" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Assigned to me"
                    toolbar={
                        <Link
                            href={urls.index}
                            className="app-index-header-btn text-sm"
                        >
                            All tickets
                        </Link>
                    }
                >
                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[720px]">
                            <thead>
                                <tr>
                                    <th>Ticket</th>
                                    <th>Company</th>
                                    <th>Priority</th>
                                    <th>Status</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {tickets.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={5}>
                                            <p className="app-index-empty">
                                                No tickets are assigned to you.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    tickets.data.map((ticket) => (
                                        <tr key={ticket.id}>
                                            <td>
                                                <div className="font-medium">
                                                    {ticket.ticket_number}
                                                </div>
                                                <div className="text-muted-foreground">
                                                    {ticket.subject}
                                                </div>
                                            </td>
                                            <td>
                                                {ticket.company_name ?? '—'}
                                            </td>
                                            <td className="capitalize">
                                                {ticket.priority}
                                            </td>
                                            <td>
                                                <WorkspaceStatusBadge
                                                    status={ticket.status}
                                                />
                                            </td>
                                            <td className="text-right">
                                                <AppIconAction
                                                    href={ticket.show_url}
                                                    label="View ticket"
                                                    icon={Eye}
                                                />
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    <TablePagination
                        baseUrl={assignedTicketsUrl}
                        meta={tickets.meta}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
