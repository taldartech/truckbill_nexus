import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import {
    TablePagination,
    type TablePaginationMeta,
} from '@/components/table-pagination';
import { WorkspaceStatusBadge } from '@/components/workspace-status-badge';

export type SupportTicketRow = {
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
    title: string;
    description?: string;
    tickets: SupportTicketRow[];
    createUrl: string;
    emptyTitle?: string;
    listUrl?: string;
    listMeta?: TablePaginationMeta;
};

export function MySupportTicketsIndex({
    title,
    description,
    tickets,
    createUrl,
    emptyTitle = 'No support tickets yet',
    listUrl,
    listMeta,
}: Props) {
    return (
        <>
            <Head title={title} />
            <AppIndexPage>
                <AppIndexListCard
                    title={title}
                    toolbar={
                        <Button
                            asChild
                            size="sm"
                            className="app-index-header-btn"
                        >
                            <Link href={createUrl}>
                                <Plus className="mr-1 size-3.5" aria-hidden />
                                Raise Ticket
                            </Link>
                        </Button>
                    }
                >
                    {description ? (
                        <p className="border-b border-[#e5e7eb] bg-[#f8fafc] px-4 py-2 text-sm text-muted-foreground">
                            {description}
                        </p>
                    ) : null}
                    {tickets.length === 0 ? (
                        <div className="px-4 py-10 text-center text-sm text-muted-foreground">
                            {emptyTitle}
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="app-index-table min-w-[640px]">
                                <thead>
                                    <tr>
                                        <th>Ticket</th>
                                        <th>Company</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {tickets.map((ticket) => (
                                        <tr key={ticket.id}>
                                            <td>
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
                                            <td>
                                                {ticket.company_name ?? '—'}
                                            </td>
                                            <td>
                                                <WorkspaceStatusBadge
                                                    status={ticket.status}
                                                />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {listUrl && listMeta ? (
                        <TablePagination baseUrl={listUrl} meta={listMeta} />
                    ) : null}
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
