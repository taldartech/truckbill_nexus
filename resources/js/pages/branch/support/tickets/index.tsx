import {
    MySupportTicketsIndex,
    type SupportTicketRow,
} from '@/components/support/my-support-tickets-index';

type Props = {
    tickets: {
        data: SupportTicketRow[];
        meta: { current_page: number; last_page: number; total: number };
    };
    links: { create: string };
};

export default function BranchSupportTicketsIndex({ tickets, links }: Props) {
    return (
        <MySupportTicketsIndex
            title="My Support Tickets"
            description="Track platform support requests across your companies."
            tickets={tickets.data}
            createUrl={links.create}
        />
    );
}
