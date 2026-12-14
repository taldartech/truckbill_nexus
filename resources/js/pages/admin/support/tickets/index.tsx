import { Head, Link, router, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Eye } from 'lucide-react';
import { PortalFlashBanner } from '@/components/admin/portal-feedback';
import { AppIconAction } from '@/components/app-icon-action';
import {
    AppIndexFilters,
    AppIndexListCard,
    AppIndexPage,
} from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { TablePagination } from '@/components/table-pagination';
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

    const applyStatusFilter = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const status = (
            event.currentTarget.elements.namedItem(
                'status',
            ) as HTMLSelectElement | null
        )?.value;
        router.get(
            urls.index,
            { status: status === 'all' ? undefined : status },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Support tickets" />
            <AppIndexPage>
                <PortalFlashBanner message={flash?.success} />
                <AppIndexListCard
                    title="All tickets"
                    toolbar={
                        <Link
                            href={urls.assigned}
                            className="app-index-header-btn text-sm"
                        >
                            Assigned to me
                        </Link>
                    }
                >
                    <AppIndexFilters onSubmit={applyStatusFilter}>
                        <div className="w-full space-y-1 sm:w-44">
                            <Label htmlFor="status">Status</Label>
                            <select
                                id="status"
                                name="status"
                                className={selectClass}
                                defaultValue={filters.status}
                            >
                                <option value="all">All</option>
                                {statuses.map((status) => (
                                    <option key={status} value={status}>
                                        {status}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="flex items-end">
                            <Button type="submit" size="sm" className="h-9">
                                Apply
                            </Button>
                        </div>
                    </AppIndexFilters>
                    <div className="overflow-x-auto">
                        <table className="app-index-table min-w-[720px]">
                            <thead>
                                <tr>
                                    <th>Ticket</th>
                                    <th>Company</th>
                                    <th>Priority</th>
                                    <th>Category</th>
                                    <th>Assignee</th>
                                    <th>Status</th>
                                    <th className="text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {tickets.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={7}>
                                            <p className="app-index-empty">
                                                No support tickets match these
                                                filters.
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
                                            <td>{ticket.category ?? '—'}</td>
                                            <td>{ticket.assignee ?? '—'}</td>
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
                        baseUrl={urls.index}
                        meta={tickets.meta}
                        query={{
                            status:
                                filters.status === 'all'
                                    ? undefined
                                    : filters.status,
                        }}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
